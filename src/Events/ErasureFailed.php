<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Throwable;

final readonly class ErasureFailed
{
    public function __construct(
        public ErasureRecord $record,
        public string $reason,
        public ?Throwable $exception = null,
        public ErasureExecutionMode $mode = ErasureExecutionMode::Normal,
    ) {}
}
