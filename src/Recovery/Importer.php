<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Lenorix\LaravelDataErasure\Enums\ConflictType;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureConflictDetected;
use Lenorix\LaravelDataErasure\Events\ErasureImported;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Journal\JournalDestination;
use Lenorix\LaravelDataErasure\Journal\JournalReader;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Throwable;

/**
 * Reconciles JSONL sources with the database.
 *
 * Importing never deletes anything and never executes an erasure: replay is a
 * separate, mandatory step after a restore.
 *
 * Memory stays bounded: ULIDs are split in buckets sized from the total size of
 * the sources, and every bucket is folded from a fresh pass over each source.
 * The result does not depend on the number of buckets, on the order of the
 * sources nor on the order of the lines.
 */
final class Importer
{
    public const BUCKET_BYTES = 33_554_432;

    private const IDENTITY_CONFLICT_MESSAGE = 'Identity conflict for request %s (%s) in %s: not imported.';

    /**
     * @param  int  $bucketBytes  Raw journal bytes folded in memory at once.
     */
    public function __construct(
        private readonly Journal $journal,
        private readonly Reconciler $reconciler,
        private readonly RetentionPolicy $retention,
        private readonly Dispatcher $events,
        private readonly RequestLock $lock,
        private readonly ImportLock $importLock,
        private readonly Repository $config,
        private readonly int $bucketBytes = self::BUCKET_BYTES,
    ) {}

    /**
     * Reconciles the table with the sources. It throws a JournalException when a source
     * does not exist or cannot be read, and a ConcurrencyException when another import runs.
     *
     * @param  list<string>  $paths
     */
    public function import(array $paths): ImportResult
    {
        return $this->importLock->run(fn (): ImportResult => $this->importLocked($paths));
    }

    /**
     * @param  list<string>  $paths
     */
    private function importLocked(array $paths): ImportResult
    {
        $result = new ImportResult;
        $sources = $this->openSources($paths);
        $destinations = $this->destinationsByKey();
        $buckets = max(1, (int) ceil(array_sum(array_column($sources, 'size')) / max(1, $this->bucketBytes)));

        /** @var array<string, true> $conflicted */
        $conflicted = [];
        $processed = 0;

        for ($bucket = 0; $bucket < $buckets; $bucket++) {
            $this->importLock->renew();
            $folds = [];

            foreach ($sources as $index => $source) {
                $folds[$index] = $this->fold($source, $bucket, $buckets, $bucket === 0, $result, $conflicted);
            }

            foreach ($this->idsOf($folds) as $id) {
                if (isset($conflicted[$id])) {
                    continue;
                }

                $this->processOne($id, $folds, $sources, $destinations, $result, $conflicted);

                if (++$processed % 500 === 0) {
                    $this->importLock->renew();
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{path: string, key: string, reader: JournalReader, size: int}>
     */
    private function openSources(array $paths): array
    {
        $sources = [];

        foreach (array_values(array_unique($paths)) as $path) {
            $reader = new JournalReader($path);

            if (! $reader->exists()) {
                throw new JournalException("The source [{$path}] does not exist.");
            }

            $sources[] = [
                'path' => $path,
                'key' => $this->key($path),
                'reader' => $reader,
                'size' => $reader->snapshotSize(),
            ];
        }

        return $sources;
    }

    /**
     * @return array<string, JournalDestination>
     */
    private function destinationsByKey(): array
    {
        $destinations = [];

        foreach ($this->journal->destinations() as $destination) {
            $destinations[$this->key($destination->path)] = $destination;
        }

        return $destinations;
    }

    private function key(string $path): string
    {
        $real = realpath($path);

        return $real === false ? $path : $real;
    }

    /**
     * Folds the lines of one source that belong to a bucket into one record per id.
     *
     * @param  array{path: string, key: string, reader: JournalReader, size: int}  $source
     * @param  array<string, true>  $conflicted
     * @return array<string, ErasureRecord>
     */
    private function fold(array $source, int $bucket, int $buckets, bool $count, ImportResult $result, array &$conflicted): array
    {
        $fold = [];

        foreach ($source['reader']->lines($source['size']) as $line) {
            if ($count) {
                $result->read++;
            }

            if ($line->record === null) {
                if ($count) {
                    $result->invalid++;
                    $result->message("Invalid line {$line->number} in {$source['path']}: {$line->error}");
                }

                continue;
            }

            $record = $line->record;

            if ($this->config->get("database.connections.{$record->connection}") === null) {
                if ($count) {
                    $result->invalid++;
                    $result->message("Invalid line {$line->number} in {$source['path']}: the connection [{$record->connection}] is not defined in the application.");
                }

                continue;
            }

            if (crc32($record->id) % $buckets !== $bucket || isset($conflicted[$record->id])) {
                continue;
            }

            if (! isset($fold[$record->id])) {
                $fold[$record->id] = $record;

                continue;
            }

            $merge = $this->reconciler->merge($fold[$record->id], $record);

            if ($merge->record === null) {
                $this->identityConflict($record->id, $merge->conflictingFields, $source['path'], $result, $conflicted);
                unset($fold[$record->id]);

                continue;
            }

            $fold[$record->id] = $merge->record;
        }

        return $fold;
    }

    /**
     * @param  array<int, array<string, ErasureRecord>>  $folds
     * @return list<string>
     */
    private function idsOf(array $folds): array
    {
        $ids = [];

        foreach ($folds as $fold) {
            foreach ($fold as $id => $_) {
                $ids[$id] = true;
            }
        }

        return array_map(static fn (int|string $id): string => (string) $id, array_keys($ids));
    }

    /**
     * @param  array<int, array<string, ErasureRecord>>  $folds
     * @param  list<array{path: string, key: string, reader: JournalReader, size: int}>  $sources
     * @param  array<string, JournalDestination>  $destinations
     * @param  array<string, true>  $conflicted
     */
    private function processOne(string $id, array $folds, array $sources, array $destinations, ImportResult $result, array &$conflicted): void
    {
        try {
            $this->lock->run($id, function () use ($id, $folds, $sources, $destinations, $result, &$conflicted): void {
                (new ErasureRequest)->getConnection()->transaction(function () use ($id, $folds, $sources, $destinations, $result, &$conflicted): void {
                    $this->reconcileOne($id, $folds, $sources, $destinations, $result, $conflicted);
                });
            });
        } catch (Throwable $exception) {
            $result->failed++;
            $result->message("Request {$id} could not be imported: {$exception->getMessage()}");
        }
    }

    /**
     * @param  array<int, array<string, ErasureRecord>>  $folds
     * @param  list<array{path: string, key: string, reader: JournalReader, size: int}>  $sources
     * @param  array<string, JournalDestination>  $destinations
     * @param  array<string, true>  $conflicted
     */
    private function reconcileOne(string $id, array $folds, array $sources, array $destinations, ImportResult $result, array &$conflicted): void
    {
        $row = ErasureRequest::withTrashed()->lockForUpdate()->find($id);
        $existing = $row === null ? null : ErasureRecord::fromModel($row);

        $representations = $existing === null ? [] : [$existing];
        $origin = [];

        foreach ($sources as $index => $source) {
            if (isset($folds[$index][$id])) {
                $representations[] = $folds[$index][$id];
                $origin[] = $source['path'];
            }
        }

        $merge = $this->reconciler->mergeAll($representations);

        if ($merge === null || $merge->record === null) {
            $this->identityConflict($id, $merge->conflictingFields ?? [], implode(', ', $origin), $result, $conflicted);

            return;
        }

        $final = $merge->record;

        if ($existing === null && $this->retention->isExpired($final)) {
            $result->expired++;

            return;
        }

        $changed = false;

        if ($existing === null) {
            ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->forceCreate($final->toModelAttributes()));
            $result->inserted++;
            $changed = true;

            $cutoff = $this->retention->cutoff();

            if ($cutoff !== null && ! $final->isExecuted() && ! $final->isCancelled() && $final->createdAt <= $cutoff) {
                $result->uncertain++;
                $result->message("Request {$id} is older than the retention period and has no execution or cancellation: it is kept, but it is unknown whether it was executed or cancelled and then purged.");
            }
        } elseif (! $final->equals($existing)) {
            ErasureRequest::withinPackageOperation(function () use ($row, $final): void {
                $row?->forceFill([
                    'executed_at' => $final->executedAt,
                    'deleted_at' => $final->deletedAt,
                    'created_at' => $final->createdAt,
                    'updated_at' => $final->updatedAt,
                ])->save();
            });
            $result->merged++;
            $changed = true;
        } else {
            $result->unchanged++;
        }

        if ($final->isExecuted() && $final->isCancelled() && ($existing === null || ! ($existing->isExecuted() && $existing->isCancelled()))) {
            $result->warnings++;
            $result->message("Request {$id} is executed and cancelled in different sources: the cancellation prevails.");
            $this->events->dispatch(new ErasureConflictDetected($id, [], implode(', ', $origin), ConflictType::ExecutedAndCancelled));
        }

        if ($changed) {
            $this->events->dispatch(new ErasureImported($final, $existing === null, implode(', ', $origin)));
        }

        $this->incorporateIntoJournal($final, $changed, $folds, $sources, $destinations, $result);
    }

    /**
     * New information also goes to the journal. A destination that is itself
     * a source and already holds exactly this representation is left alone, so
     * importing the own journal never rewrites it.
     *
     * @param  array<int, array<string, ErasureRecord>>  $folds
     * @param  list<array{path: string, key: string, reader: JournalReader, size: int}>  $sources
     * @param  array<string, JournalDestination>  $destinations
     */
    private function incorporateIntoJournal(ErasureRecord $final, bool $changed, array $folds, array $sources, array $destinations, ImportResult $result): void
    {
        $holders = [];

        foreach ($sources as $index => $source) {
            if (isset($folds[$index][$final->id])) {
                $holders[$source['key']] = $folds[$index][$final->id];
            }
        }

        $isSource = array_column($sources, 'key', 'key');

        foreach ($destinations as $key => $destination) {
            $needs = isset($isSource[$key])
                ? ! isset($holders[$key]) || ! $holders[$key]->equals($final)
                : $changed;

            if (! $needs) {
                continue;
            }

            try {
                $destination->file->append($final->toJsonLine());
            } catch (Throwable $exception) {
                $result->journalFailures++;
                $result->message("Journal [{$destination->path}] could not receive request {$final->id}: {$exception->getMessage()}");
                $this->events->dispatch(new ErasureJournalFailed($final, $destination->path, $exception->getMessage()));
            }
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, true>  $conflicted
     */
    private function identityConflict(string $id, array $fields, string $source, ImportResult $result, array &$conflicted): void
    {
        if (isset($conflicted[$id])) {
            return;
        }

        $conflicted[$id] = true;
        $result->conflicts++;
        $result->message(sprintf(self::IDENTITY_CONFLICT_MESSAGE, $id, implode(', ', $fields), $source));
        $this->events->dispatch(new ErasureConflictDetected($id, $fields, $source, ConflictType::Identity));
    }
}
