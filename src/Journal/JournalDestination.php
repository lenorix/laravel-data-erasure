<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

/**
 * One configured journal location with the tools to write and read it.
 */
final readonly class JournalDestination
{
    public JournalFile $file;

    public JournalReader $reader;

    public function __construct(public string $path, bool $fsync)
    {
        $this->file = new JournalFile($path, $fsync);
        $this->reader = new JournalReader($path);
    }
}
