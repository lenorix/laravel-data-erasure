<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution;

/**
 * Outcome of a batch of executions.
 */
final class ExecutionSummary
{
    public int $examined = 0;

    /** Applied and recorded. */
    public int $executed = 0;

    /** Not applied (or not recorded): they stay pending and can be retried. */
    public int $failed = 0;

    /** No longer eligible when their turn came (cancelled, executed or not effective). */
    public int $skipped = 0;

    /** Another process was working on them. */
    public int $locked = 0;

    /** Not tried because an earlier operation of their batch was not executed in this run. */
    public int $waiting = 0;

    /** An import was running: nothing was examined, the next run will do it. */
    public bool $paused = false;

    /** @var list<string> */
    public array $failures = [];

    /**
     * Things worth reading that do not fail the run.
     *
     * @var list<string>
     */
    public array $warnings = [];

    public function hasErrors(): bool
    {
        return $this->failed > 0;
    }
}
