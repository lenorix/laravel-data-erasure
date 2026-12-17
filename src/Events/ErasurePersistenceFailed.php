<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Registration\PersistenceResult;

/**
 * The database write failed. Check $result->lost(): when the journal holds the
 * request the next turn of erasure:process repairs it by itself (or run erasure:import).
 */
final readonly class ErasurePersistenceFailed
{
    public function __construct(public ErasureRecord $record, public PersistenceResult $result) {}
}
