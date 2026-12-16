<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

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
        if (! $this->enabled()) {
            return AppendResult::disabled();
        }

        try {
            $destinations = $this->destinations();
        } catch (Throwable $exception) {
            return new AppendResult(true, 1, ['configuration' => $exception->getMessage()]);
        }

        $line = $record->toJsonLine();
        $failures = [];

        foreach ($destinations as $destination) {
            try {
                $destination->file->append($line);
            } catch (Throwable $exception) {
                $failures[$destination->path] = $exception->getMessage();
            }
        }

        return new AppendResult(true, count($destinations), $failures);
    }
}
