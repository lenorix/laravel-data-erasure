<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Registration\PersistenceResult;

final readonly class ErasureRegistered
{
    public function __construct(public ErasureRecord $record, public PersistenceResult $result) {}
}
