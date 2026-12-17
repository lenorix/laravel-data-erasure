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
        /** The write waits for the commit of the caller's transaction (see Journal::appendAfterCommit). */
        public bool $deferred = false,
    ) {}

    public static function disabled(): self
    {
        return new self(false, 0, []);
    }

    /**
     * The line is written when the caller's transaction commits, and never if it rolls back.
     */
    public static function deferred(int $destinations): self
    {
        return new self(true, $destinations, [], true);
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
