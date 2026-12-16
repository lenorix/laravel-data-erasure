<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * Outcome of merging two representations of the same request.
 */
final readonly class MergeResult
{
    /**
     * @param  list<string>  $conflictingFields
     */
    private function __construct(
        public ?ErasureRecord $record,
        public bool $changed,
        public array $conflictingFields,
    ) {}

    public static function merged(ErasureRecord $record, bool $changed): self
    {
        return new self($record, $changed, []);
    }

    /**
     * @param  list<string>  $fields
     */
    public static function conflict(array $fields): self
    {
        return new self(null, false, $fields);
    }

    public function hasConflict(): bool
    {
        return $this->record === null;
    }
}
