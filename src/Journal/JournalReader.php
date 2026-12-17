<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Closure;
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
     * Offset just after the last line break: the part of the file made of
     * complete lines. A writer in the middle of an append is never included.
     */
    public function completeSize(): int
    {
        $size = $this->snapshotSize();

        if ($size === 0) {
            return 0;
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new JournalException("Cannot open the journal [{$this->path}] for reading.");
        }

        try {
            $end = $size;

            while ($end > 0) {
                $start = max(0, $end - 65536);

                if (fseek($handle, $start) !== 0) {
                    throw new JournalException("Cannot read the journal [{$this->path}].");
                }

                $chunk = (string) fread($handle, max(1, $end - $start));
                $found = strrpos($chunk, "\n");

                if ($found !== false) {
                    return $start + $found + 1;
                }

                $end = $start;
            }

            return 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Where the recent part of the journal starts, counting from the end: the offset after the
     * last line of the first run of old lines (for which $isOld is true) that adds up to at
     * least $toleranceBytes; 0 when there is none. Lines are appended in time order, but a
     * few old ones can sit among the recent (a repair appends the state of an old request), so
     * one old line does not end the search: a long run of them does. It reads backwards in
     * blocks and stops there: its cost does not depend on the size of the file.
     *
     * @param  Closure(ErasureRecord): bool  $isOld
     *
     * @throws JournalException
     */
    public function offsetOfRecent(Closure $isOld, int $toleranceBytes = 1_048_576): int
    {
        $end = $this->completeSize();

        if ($end === 0) {
            return 0;
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new JournalException("Cannot open the journal [{$this->path}] for reading.");
        }

        try {
            $carry = '';
            $position = $end;
            $runEnd = null;
            $runBytes = 0;

            while ($position > 0) {
                $start = max(0, $position - 65536);

                if (fseek($handle, $start) !== 0) {
                    throw new JournalException("Cannot read the journal [{$this->path}].");
                }

                $text = (string) fread($handle, max(1, $position - $start)).$carry;
                $position = $start;
                $parts = explode("\n", $text);
                array_pop($parts); // what follows the last line break: nothing
                $offsets = [];
                $cursor = $start;

                foreach ($parts as $part) {
                    $offsets[] = $cursor;
                    $cursor += strlen($part) + 1;
                }

                for ($i = count($parts) - 1; $i >= ($start === 0 ? 0 : 1); $i--) {
                    $line = trim($parts[$i]);

                    if ($line === '') {
                        continue;
                    }

                    try {
                        $record = ErasureRecord::fromJsonLine($line);
                    } catch (InvalidErasureRecordException) {
                        continue;
                    }

                    if (! $isOld($record)) {
                        $runEnd = null;
                        $runBytes = 0;

                        continue;
                    }

                    $runEnd ??= $offsets[$i] + strlen($parts[$i]) + 1;
                    $runBytes += strlen($parts[$i]) + 1;

                    if ($runBytes >= $toleranceBytes) {
                        return $runEnd;
                    }
                }

                // The first piece may be the end of a line that starts in the previous block.
                $carry = $start === 0 || $parts === [] ? '' : $parts[0]."\n";

                if (strlen($carry) > $this->maxLineBytes) {
                    $carry = '';
                }
            }

            return 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  int|null  $untilByte  Stop after the line that crosses this offset.
     * @param  int  $fromByte  Start at this offset, which must be the start of a line.
     * @return Generator<int, JournalLine>
     *
     * @throws JournalException
     */
    public function lines(?int $untilByte = null, int $fromByte = 0): Generator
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
            $position = $fromByte;

            if ($fromByte > 0 && fseek($handle, $fromByte) !== 0) {
                throw new JournalException("Cannot read the journal [{$this->path}].");
            }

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
