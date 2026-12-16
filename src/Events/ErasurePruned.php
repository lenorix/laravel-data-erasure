<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

final readonly class ErasurePruned
{
    public function __construct(public int $count) {}
}
