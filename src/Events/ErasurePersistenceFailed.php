<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Registration\PersistenceResult;

/**
 * The database write failed. Check $result->lost(): when the journal holds the
 * request it can be recovered with erasure:import or retried with persist().
 */
final readonly class ErasurePersistenceFailed
{
    public function __construct(public ErasureRecord $record, public PersistenceResult $result) {}
}
