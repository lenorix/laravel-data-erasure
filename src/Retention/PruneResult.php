<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Retention;

final class PruneResult
{
    public bool $dryRun = false;

    /** Requests whose retention has expired. */
    public int $eligible = 0;

    /** Requests physically removed from the database. */
    public int $deleted = 0;

    /** Requests removed from journals (summed over destinations). */
    public int $journalRemoved = 0;

    /** Journal destinations rewritten. */
    public int $journalsCompacted = 0;

    /** @var list<string> */
    public array $errors = [];

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }
}
