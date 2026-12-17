<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Closure;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Throwable;

/**
 * Rewrites a journal keeping one folded line per non-expired request.
 *
 * It is the one controlled exception to the append-only behaviour. The new file
 * is written next to the original, checked, and only then renamed over it: on
 * any failure the original is untouched. Appends wait only for the final swap.
 */
final readonly class Compactor
{
    private const CATCH_UP_PASSES = 8;

    public function __construct(
        private Reconciler $reconciler,
        private int $bucketBytes = 33_554_432,
        private int $lockedTailBytes = 1_048_576,
    ) {}

    /**
     * Compaction reads the journal without blocking appends: it folds what exists,
     * then keeps copying what was appended meanwhile until little is left, and only
     * then takes the append lock to copy the last bytes and swap the file. Appends
     * only ever add at the end, so the offsets already read stay valid.
     *
     * @param  Closure(ErasureRecord): bool  $isExpired  Decides from the folded request whether to forget it.
     * @param  (Closure(string): void)|null  $beforeSwap  Called with the temporary path just before the rename (tests).
     * @param  (Closure(list<ErasureRecord>): void)|null  $prepare  Called with the folded requests of each bucket before they are judged, to load what the decision needs in bulk.
     *
     * @throws JournalException
     */
    public function compact(JournalDestination $destination, Closure $isExpired, bool $fsync = true, ?Closure $beforeSwap = null, ?Closure $prepare = null): CompactionResult
    {
        return $destination->file->withCompactionLock(function () use ($destination, $isExpired, $fsync, $beforeSwap, $prepare): CompactionResult {
            if (! $destination->reader->exists()) {
                return new CompactionResult($destination->path, 0, 0, 0);
            }

            $temporary = $destination->path.'.compact.'.bin2hex(random_bytes(4)).'.tmp';
            $handle = @fopen($temporary, 'wb');

            if ($handle === false) {
                throw new JournalException("Cannot write the compacted journal [{$temporary}].");
            }

            try {
                $tail = ['valid' => 0, 'invalid' => 0];
                $fold = $this->fold($destination, $handle, $isExpired, $prepare);
                $position = $fold['position'];

                for ($pass = 0; $pass < self::CATCH_UP_PASSES; $pass++) {
                    $end = $destination->reader->completeSize();

                    if ($end - $position <= $this->lockedTailBytes) {
                        break;
                    }

                    $this->copyTail($destination, $handle, $position, $end, $tail);
                    $position = $end;
                }

                $this->flush($handle, $fsync);

                $destination->file->withLock(function () use ($destination, $handle, $position, &$tail, $fsync, $beforeSwap, $temporary, $fold): void {
                    $end = $destination->reader->snapshotSize();

                    if ($end > $position) {
                        $this->copyTail($destination, $handle, $position, $end, $tail);
                    }

                    $this->flush($handle, $fsync);
                    fclose($handle);

                    $this->validate($temporary, $fold['kept'] + $tail['valid'], $fold['invalid'] + $tail['invalid']);

                    if ($beforeSwap !== null) {
                        $beforeSwap($temporary);
                    }

                    if (! @rename($temporary, $destination->path)) {
                        throw new JournalException("Cannot replace the journal [{$destination->path}].");
                    }
                });

                return new CompactionResult($destination->path, $fold['kept'], $fold['expired'], $fold['invalid']);
            } catch (Throwable $exception) {
                if (is_resource($handle)) {
                    fclose($handle);
                }

                @unlink($temporary);

                throw $exception instanceof JournalException ? $exception : new JournalException($exception->getMessage(), 0, $exception);
            }
        });
    }

    /**
     * What compact() would do, without writing anything: the same fold and the
     * same decisions of $isExpired, over a snapshot of the journal.
     *
     * @param  Closure(ErasureRecord): bool  $isExpired
     * @param  (Closure(list<ErasureRecord>): void)|null  $prepare
     *
     * @throws JournalException
     */
    public function preview(JournalDestination $destination, Closure $isExpired, ?Closure $prepare = null): CompactionResult
    {
        if (! $destination->reader->exists()) {
            return new CompactionResult($destination->path, 0, 0, 0);
        }

        try {
            $fold = $this->fold($destination, null, $isExpired, $prepare);
        } catch (Throwable $exception) {
            throw $exception instanceof JournalException ? $exception : new JournalException($exception->getMessage(), 0, $exception);
        }

        return new CompactionResult($destination->path, $fold['kept'], $fold['expired'], $fold['invalid']);
    }

    /**
     * @param  resource  $handle
     */
    private function flush($handle, bool $fsync): void
    {
        if (! fflush($handle) || ($fsync && ! fsync($handle))) {
            throw new JournalException('Cannot flush the compacted journal.');
        }
    }

    /**
     * Copies the lines between two offsets (both on a line start) as they are.
     *
     * @param  resource  $handle
     * @param  array{valid: int, invalid: int}  $counts
     */
    private function copyTail(JournalDestination $destination, $handle, int $from, int $to, array &$counts): void
    {
        foreach ($destination->reader->lines($to, $from) as $line) {
            if ($line->record !== null) {
                $text = $line->record->toJsonLine();
                $counts['valid']++;
            } elseif ($line->raw !== null) {
                $text = $line->raw;
                $counts['invalid']++;
            } else {
                throw new JournalException('A line appended while compacting cannot be carried over: resolve it before compacting.');
            }

            if (fwrite($handle, $text."\n") === false) {
                throw new JournalException('Cannot write the compacted journal.');
            }
        }
    }

    /**
     * @param  resource|null  $handle  Where the kept lines go; null only counts them.
     * @return array{kept: int, expired: int, invalid: int, position: int}
     */
    private function fold(JournalDestination $destination, $handle, Closure $isExpired, ?Closure $prepare = null): array
    {
        $size = $destination->reader->completeSize();
        $buckets = max(1, (int) ceil($size / max(1, $this->bucketBytes)));

        $kept = 0;
        $expired = 0;
        $invalid = 0;

        for ($bucket = 0; $bucket < $buckets; $bucket++) {
            $fold = [];

            foreach ($destination->reader->lines($size) as $line) {
                if ($line->record === null) {
                    if ($bucket === 0) {
                        if ($line->raw === null) {
                            throw new JournalException("Line {$line->number} of the journal cannot be carried over: resolve it before compacting.");
                        }

                        // Not understood by this version (corrupt or newer format): never discard it.
                        if ($handle !== null && fwrite($handle, $line->raw."\n") === false) {
                            throw new JournalException('Cannot write the compacted journal.');
                        }

                        $invalid++;
                    }

                    continue;
                }

                $record = $line->record;

                if (crc32($record->id) % $buckets !== $bucket) {
                    continue;
                }

                if (! isset($fold[$record->id])) {
                    $fold[$record->id] = $record;

                    continue;
                }

                $merge = $this->reconciler->merge($fold[$record->id], $record);

                if ($merge->record === null) {
                    throw new JournalException("The journal has an identity conflict for request {$record->id}: resolve it before compacting.");
                }

                $fold[$record->id] = $merge->record;
            }

            if ($prepare !== null) {
                $prepare(array_values($fold));
            }

            foreach ($fold as $record) {
                if ($isExpired($record)) {
                    $expired++;

                    continue;
                }

                if ($handle !== null && fwrite($handle, $record->toJsonLine()."\n") === false) {
                    throw new JournalException('Cannot write the compacted journal.');
                }

                $kept++;
            }
        }

        return ['kept' => $kept, 'expired' => $expired, 'invalid' => $invalid, 'position' => $size];
    }

    private function validate(string $temporary, int $expected, int $expectedInvalid): void
    {
        $valid = 0;
        $invalid = 0;

        foreach ((new JournalReader($temporary))->lines() as $line) {
            if ($line->record === null) {
                $invalid++;

                continue;
            }

            $valid++;
        }

        if ($invalid !== $expectedInvalid) {
            throw new JournalException('The compacted journal lost lines it could not understand.');
        }

        if ($valid !== $expected) {
            throw new JournalException("The compacted journal has {$valid} requests, expected {$expected}.");
        }
    }
}
