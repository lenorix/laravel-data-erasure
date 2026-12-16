<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * One non-empty line of a journal: either a valid record or an invalid line.
 */
final readonly class JournalLine
{
    private function __construct(
        public int $number,
        public ?ErasureRecord $record,
        public ?string $error,
        public ?string $raw = null,
    ) {}

    public static function valid(int $number, ErasureRecord $record): self
    {
        return new self($number, $record, null);
    }

    public static function invalid(int $number, string $error, ?string $raw = null): self
    {
        return new self($number, null, $error, $raw);
    }

    public function isValid(): bool
    {
        return $this->record !== null;
    }
}
