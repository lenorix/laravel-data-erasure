<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution\Strategies;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;

interface Strategy
{
    /**
     * Applies the erasure. Return normally only when it is done: any exception
     * (or a missing confirmation) keeps the request pending.
     *
     * Implementations must be idempotent: a request can be applied again by replay.
     */
    public function execute(ErasureRecord $record, ErasureExecutionMode $mode): void;
}
