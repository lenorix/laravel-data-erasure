<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Generator;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;

/**
 * Streams a journal line by line without loading it in memory.
 *
 * It is tolerant: a corrupt, truncated or oversized line is reported as an
 * invalid line and reading goes on with the next one.
 */
final class JournalReader
{
    public const MAX_LINE_BYTES = 1_048_576;

    public function __construct(private readonly string $path, private readonly int $maxLineBytes = self::MAX_LINE_BYTES) {}

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Size of the file right now. Pass it to lines() to read only what existed
     * at this moment, so what is appended meanwhile is never read back.
     */
    public function snapshotSize(): int
    {
        if (! $this->exists()) {
            return 0;
        }

        clearstatcache(true, $this->path);

        $size = filesize($this->path);

        return $size === false ? 0 : $size;
    }

    /**
     * @param  int|null  $untilByte  Stop after the line that crosses this offset.
     * @return Generator<int, JournalLine>
     *
     * @throws JournalException
     */
    public function lines(?int $untilByte = null): Generator
    {
        if (! $this->exists()) {
            return;
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new JournalException("Cannot open the journal [{$this->path}] for reading.");
        }

        try {
            $number = 0;
            $position = 0;

            while (! feof($handle) && ($untilByte === null || $position < $untilByte)) {
                [$raw, $bytes, $oversized] = $this->readLine($handle);

                $position += $bytes;

                if ($raw === null) {
                    break;
                }

                $number++;
                $line = trim($raw);

                if ($line === '' && ! $oversized) {
                    continue;
                }

                if ($oversized) {
                    yield JournalLine::invalid($number, 'The line exceeds the maximum size.');

                    continue;
                }

                yield $this->parse($number, $line);
            }
        } finally {
            fclose($handle);
        }
    }

    private function parse(int $number, string $line): JournalLine
    {
        try {
            return JournalLine::valid($number, ErasureRecord::fromJsonLine($line));
        } catch (InvalidErasureRecordException $exception) {
            return JournalLine::invalid($number, $exception->getMessage(), $line);
        }
    }

    /**
     * @param  resource  $handle
     * @return array{0: string|null, 1: int, 2: bool} line, bytes consumed, oversized
     */
    private function readLine($handle): array
    {
        $buffer = '';
        $bytes = 0;
        $oversized = false;

        while (($chunk = fgets($handle, 8192)) !== false) {
            $bytes += strlen($chunk);

            if (! $oversized) {
                $buffer .= $chunk;

                if (strlen($buffer) > $this->maxLineBytes) {
                    $oversized = true;
                    $buffer = '';
                }
            }

            if (str_ends_with($chunk, "\n")) {
                break;
            }
        }

        if ($bytes === 0) {
            return [null, 0, false];
        }

        return [$buffer, $bytes, $oversized];
    }
}
