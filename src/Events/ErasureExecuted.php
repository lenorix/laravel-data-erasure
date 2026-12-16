<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;

final readonly class ErasureExecuted
{
    public function __construct(
        public ErasureRecord $record,
        public ErasureExecutionMode $mode = ErasureExecutionMode::Normal,
    ) {}
}
