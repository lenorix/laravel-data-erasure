<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

/**
 * Metrics of an import. Warnings never make an import fail; errors do.
 */
final class ImportResult
{
    public const MAX_MESSAGES = 200;

    /** Lines processed (valid and invalid). */
    public int $read = 0;

    /** New requests. */
    public int $inserted = 0;

    /** Existing requests that were reconciled with new information. */
    public int $merged = 0;

    /** Existing requests that needed no change. */
    public int $unchanged = 0;

    /** Identity conflicts (errors). */
    public int $conflicts = 0;

    /** Expired requests that were not recovered. */
    public int $expired = 0;

    /** Invalid lines. */
    public int $invalid = 0;

    /** Operations that failed. */
    public int $failed = 0;

    /** Journal destinations that could not receive the recovered information. */
    public int $journalFailures = 0;

    /** Executed-and-cancelled requests found (warnings). */
    public int $warnings = 0;

    /** Old requests inserted without any known final state (warnings). */
    public int $uncertain = 0;

    /** @var list<string> */
    public array $messages = [];

    public function message(string $message): void
    {
        if (count($this->messages) < self::MAX_MESSAGES) {
            $this->messages[] = $message;
        }
    }

    /**
     * Something the operator must look at: the command exits with an error.
     */
    public function hasErrors(): bool
    {
        return $this->conflicts + $this->invalid + $this->failed + $this->journalFailures > 0;
    }

    /**
     * The database or a journal received something new: replay is needed.
     */
    public function changedAnything(): bool
    {
        return $this->inserted + $this->merged > 0;
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'read' => $this->read,
            'inserted' => $this->inserted,
            'merged' => $this->merged,
            'unchanged' => $this->unchanged,
            'conflicts' => $this->conflicts,
            'expired' => $this->expired,
            'invalid' => $this->invalid,
            'failed' => $this->failed,
            'journal_failures' => $this->journalFailures,
            'warnings' => $this->warnings,
            'uncertain' => $this->uncertain,
        ];
    }
}
