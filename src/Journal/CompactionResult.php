<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

final readonly class CompactionResult
{
    public function __construct(
        public string $path,
        /** Requests kept (one folded line each). */
        public int $kept,
        /** Requests removed because they expired. */
        public int $expired,
        /** Invalid lines that were dropped. */
        public int $invalidLines,
    ) {}
}
