<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Retention;

final class PruneResult
{
    public bool $dryRun = false;

    /** Requests whose retention has expired (before the batch and journal rules below). */
    public int $eligible = 0;

    /** Requests physically removed from the database (in a dry run: that would be). */
    public int $deleted = 0;

    /** Requests removed from journals, summed over destinations (in a dry run: that would be). */
    public int $journalRemoved = 0;

    /** Journal destinations rewritten (in a dry run: that would be). */
    public int $journalsCompacted = 0;

    /** An import was running: nothing was done, the next run will do it. */
    public bool $paused = false;

    /** @var list<string> */
    public array $errors = [];

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }
}
