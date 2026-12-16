<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

/**
 * Two representations of the same request id disagree on identity fields.
 * Neither is merged and nothing about the conflict is stored.
 */
final readonly class ErasureConflictDetected
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(
        public string $id,
        public array $fields,
        public string $source,
    ) {}
}
