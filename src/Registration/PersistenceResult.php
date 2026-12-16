<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Lenorix\LaravelDataErasure\ErasureRecord;
use Throwable;

/**
 * What happened when a request was written to the journal and the database.
 *
 * Persistence is best effort: one side may fail while the other succeeds
 * (degraded). Only when both fail is an exception thrown.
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
    ) {}

    public function databasePersisted(): bool
    {
        return $this->databaseError === null;
    }

    /**
     * True when the journal is disabled or at least one destination was written.
     */
    public function journalPersisted(): bool
    {
        if (! $this->journalEnabled) {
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
