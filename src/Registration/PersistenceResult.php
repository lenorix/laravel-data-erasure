<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Lenorix\LaravelDataErasure\ErasureRecord;
use Throwable;

/**
 * What happened when a request was written to the journal and the database.
 *
 * Registering is best effort: one side may fail while the other succeeds
 * (degraded). Only when both fail is an exception thrown. A cancellation is not: it needs
 * the database (it throws, writing nothing, when it fails) and only the journal can be degraded.
 */
final readonly class PersistenceResult
{
    /**
     * @param  array<string, string>  $journalFailures  destination => error message
     */
    public function __construct(
        public ErasureRecord $record,
        public bool $journalEnabled,
        public int $journalDestinations,
        public array $journalFailures,
        public ?Throwable $databaseError,
        /** The journal line is written when the caller's transaction commits. */
        public bool $journalDeferred = false,
    ) {}

    /**
     * Nothing had to be written: the request was already in the requested state.
     */
    public static function unchanged(ErasureRecord $record): self
    {
        return new self($record, false, 0, [], null);
    }

    public function databasePersisted(): bool
    {
        return $this->databaseError === null;
    }

    /**
     * True when the journal is disabled or at least one destination was written.
     */
    public function journalPersisted(): bool
    {
        if (! $this->journalEnabled || $this->journalDeferred) {
            return true;
        }

        return count($this->journalFailures) < $this->journalDestinations;
    }

    /**
     * Everything that was asked for was written.
     */
    public function fullyPersisted(): bool
    {
        return $this->databasePersisted() && $this->journalFailures === [];
    }

    public function degraded(): bool
    {
        return ! $this->fullyPersisted();
    }

    /**
     * Neither side holds the request: the caller must be told.
     */
    public function lost(): bool
    {
        return ! $this->databasePersisted() && (! $this->journalEnabled || ! $this->journalPersisted());
    }
}
