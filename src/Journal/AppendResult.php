<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

/**
 * Outcome of writing one line to every journal destination.
 */
final readonly class AppendResult
{
    /**
     * @param  array<string, string>  $failures  destination path => error message
     */
    public function __construct(
        public bool $enabled,
        public int $destinations,
        public array $failures,
    ) {}

    public static function disabled(): self
    {
        return new self(false, 0, []);
    }

    /**
     * True when the journal is disabled or at least one destination has the line.
     */
    public function succeeded(): bool
    {
        return ! $this->enabled || count($this->failures) < $this->destinations;
    }

    public function complete(): bool
    {
        return $this->failures === [];
    }
}
