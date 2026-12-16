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
 * It is the one controlled exception to the append-only behaviour. It holds the
 * journal lock for the whole operation, so concurrent appends wait and then
 * land in the new file. The new file is written next to the original, checked,
 * and only then renamed over it: on any failure the original is untouched.
 */
final readonly class Compactor
{
    public function __construct(
        private Reconciler $reconciler,
        private int $bucketBytes = 33_554_432,
    ) {}

    /**
     * @param  Closure(ErasureRecord): bool  $isExpired  Decides from the folded request whether to forget it.
     * @param  (Closure(string): void)|null  $beforeSwap  Called with the temporary path just before the rename (tests).
     *
     * @throws JournalException
     */
    public function compact(JournalDestination $destination, Closure $isExpired, bool $fsync = true, ?Closure $beforeSwap = null): CompactionResult
    {
        return $destination->file->withLock(function () use ($destination, $isExpired, $fsync, $beforeSwap): CompactionResult {
            if (! $destination->reader->exists()) {
                return new CompactionResult($destination->path, 0, 0, 0);
            }

            $temporary = $destination->path.'.compact.'.bin2hex(random_bytes(4)).'.tmp';

            try {
                $result = $this->writeCompacted($destination, $temporary, $isExpired, $fsync);

                if ($beforeSwap !== null) {
                    $beforeSwap($temporary);
                }

                if (! @rename($temporary, $destination->path)) {
                    throw new JournalException("Cannot replace the journal [{$destination->path}].");
                }

                return $result;
            } catch (Throwable $exception) {
                @unlink($temporary);

                throw $exception instanceof JournalException ? $exception : new JournalException($exception->getMessage(), 0, $exception);
            }
        });
    }

    private function writeCompacted(JournalDestination $destination, string $temporary, Closure $isExpired, bool $fsync): CompactionResult
    {
        $size = $destination->reader->snapshotSize();
        $buckets = max(1, (int) ceil($size / max(1, $this->bucketBytes)));

        $handle = @fopen($temporary, 'wb');

        if ($handle === false) {
            throw new JournalException("Cannot write the compacted journal [{$temporary}].");
        }

        $kept = 0;
        $expired = 0;
        $invalid = 0;

        try {
            for ($bucket = 0; $bucket < $buckets; $bucket++) {
                $fold = [];

                foreach ($destination->reader->lines($size) as $line) {
                    if ($line->record === null) {
                        if ($bucket === 0) {
                            if ($line->raw === null) {
                                throw new JournalException("Line {$line->number} of the journal cannot be carried over: resolve it before compacting.");
                            }

                            // Not understood by this version (corrupt or newer format): never discard it.
                            if (fwrite($handle, $line->raw."\n") === false) {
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

                foreach ($fold as $record) {
                    if ($isExpired($record)) {
                        $expired++;

                        continue;
                    }

                    if (fwrite($handle, $record->toJsonLine()."\n") === false) {
                        throw new JournalException('Cannot write the compacted journal.');
                    }

                    $kept++;
                }
            }

            if (! fflush($handle) || ($fsync && ! fsync($handle))) {
                throw new JournalException('Cannot flush the compacted journal.');
            }
        } finally {
            fclose($handle);
        }

        $this->validate($temporary, $kept, $invalid);

        return new CompactionResult($destination->path, $kept, $expired, $invalid);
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
