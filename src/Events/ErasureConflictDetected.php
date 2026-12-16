<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\Enums\ConflictType;

/**
 * A reconciliation found a contradiction.
 *
 * Identity conflicts: the representations are not merged and nothing about
 * the conflict is stored, so it is detected again on every import.
 * Executed-and-cancelled: the cancellation prevails.
 */
final readonly class ErasureConflictDetected
{
    /**
     * @param  list<string>  $fields  Differing identity fields (empty for executed-and-cancelled).
     */
    public function __construct(
        public string $id,
        public array $fields,
        public string $source,
        public ConflictType $type = ConflictType::Identity,
    ) {}
}
