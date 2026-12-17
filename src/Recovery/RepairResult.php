<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

/**
 * What one automatic repair pass looked at and fixed.
 */
final class RepairResult
{
    /** The pass did not run: an import is running or there is no journal. */
    public bool $skipped = false;

    /** Requests compared (those changed in the window, in the database or in the journal). */
    public int $examined = 0;

    /** Requests written or completed in the database. */
    public int $database = 0;

    /** Requests appended to a journal that lacked them. */
    public int $journal = 0;

    /** Requests that could not be repaired now; the next pass tries again. */
    public int $failed = 0;

    /** The pass stopped at its limit of writes; the next pass goes on. */
    public bool $capped = false;

    /** Requests whose identity differs between the database and the journal: reported, never touched. */
    public int $conflicts = 0;

    /** @var list<string> */
    public array $messages = [];

    public function repaired(): int
    {
        return $this->database + $this->journal;
    }

    public function complete(): bool
    {
        return ! $this->skipped && $this->failed === 0 && ! $this->capped;
    }
}
