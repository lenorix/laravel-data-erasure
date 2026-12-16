<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Lenorix\LaravelDataErasure\Enums\BatchState;

/**
 * How far a batch of erasure requests has got: `executed` of `total`.
 */
final readonly class BatchStatus
{
    public function __construct(
        public string $id,
        public BatchState $state,
        public int $total,
        public int $executed,
        public int $pending,
        public int $cancelled,
    ) {}

    public function isComplete(): bool
    {
        return $this->state === BatchState::Complete;
    }

    public function isCancelled(): bool
    {
        return $this->state === BatchState::Cancelled;
    }

    /**
     * For example `1/3`.
     */
    public function progress(): string
    {
        return "{$this->executed}/{$this->total}";
    }
}
