<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Closure;
use Illuminate\Database\Connection;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Throwable;

/**
 * The independent JSONL journal: every write goes to every destination.
 *
 * A failing destination never prevents the others from being written; the
 * result tells which ones failed so the caller can report a degraded state.
 */
final readonly class Journal
{
    public function __construct(private ErasureConfig $config) {}

    public function enabled(): bool
    {
        return $this->config->journalEnabled();
    }

    /**
     * @return list<JournalDestination>
     */
    public function destinations(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $path = $this->config->journalPath();

        // One local file today. The list shape is kept so more destinations
        // (for example Laravel filesystem disks) can be added later.
        return $path === null ? [] : [new JournalDestination($path, $this->config->fsync())];
    }

    public function append(ErasureRecord $record): AppendResult
    {
        return $this->appendMany([$record]);
    }

    /**
     * Like appendMany(), but when the caller is inside a database transaction of its
     * own the write waits for its commit, so a rollback leaves nothing in the journal.
     *
     * @param  list<ErasureRecord>  $records
     * @param  Closure(AppendResult): void  $onFailure  Called with the result of a deferred write that failed.
     */
    public function appendAfterCommit(array $records, ?Connection $connection, bool $defer, Closure $onFailure): AppendResult
    {
        if (! $defer || $connection === null || ! $this->enabled()) {
            return $this->appendMany($records);
        }

        try {
            $destinations = count($this->destinations());
        } catch (Throwable) {
            return $this->appendMany($records); // reports the configuration failure now
        }

        $connection->afterCommit(function () use ($records, $onFailure): void {
            $result = $this->appendMany($records);

            if ($result->failures !== []) {
                $onFailure($result);
            }
        });

        return AppendResult::deferred($destinations);
    }

    /**
     * Writes several records together, in order, as one append.
     *
     * @param  list<ErasureRecord>  $records
     */
    public function appendMany(array $records): AppendResult
    {
        if (! $this->enabled()) {
            return AppendResult::disabled();
        }

        try {
            $destinations = $this->destinations();
        } catch (Throwable $exception) {
            return new AppendResult(true, 1, ['configuration' => $exception->getMessage()]);
        }

        $lines = array_map(static fn (ErasureRecord $record): string => $record->toJsonLine(), $records);
        $failures = [];

        foreach ($destinations as $destination) {
            try {
                $destination->file->appendLines($lines);
            } catch (Throwable $exception) {
                $failures[$destination->path] = $exception->getMessage();
            }
        }

        return new AppendResult(true, count($destinations), $failures);
    }
}
