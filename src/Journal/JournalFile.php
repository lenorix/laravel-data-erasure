<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Journal;

use Closure;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;

/**
 * One append-only JSONL file on a local filesystem.
 *
 * Every operation that touches the file (append, compaction) holds an
 * exclusive lock on a sidecar file (`<path>.lock`). The lock lives on its own
 * file so that compaction can replace the data file with a rename while
 * writers wait: they open the data file only after they got the lock.
 */
final class JournalFile
{
    /** @var Closure(resource): bool */
    private Closure $syncer;

    /**
     * @param  (Closure(resource): bool)|null  $syncer  Flushes a handle to stable storage. Injectable for tests.
     */
    public function __construct(
        public readonly string $path,
        private readonly bool $fsync = true,
        ?Closure $syncer = null,
    ) {
        $this->syncer = $syncer ?? static fn ($handle): bool => is_resource($handle) && fsync($handle);
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function lockPath(): string
    {
        return $this->path.'.lock';
    }

    /**
     * Appends one complete line. A trailing newline is added; the line itself
     * must not contain line breaks.
     *
     * @throws JournalException
     */
    public function append(string $line): void
    {
        $this->appendLines([$line]);
    }

    /**
     * Appends several complete lines in order, under one lock and with one
     * write and one sync, so a batch of requests reaches the journal together.
     *
     * @param  list<string>  $lines
     *
     * @throws JournalException
     */
    public function appendLines(array $lines): void
    {
        foreach ($lines as $line) {
            if (str_contains($line, "\n") || str_contains($line, "\r")) {
                throw new JournalException('A journal line cannot contain line breaks.');
            }
        }

        if ($lines === []) {
            return;
        }

        $this->withLock(function () use ($lines): void {
            $handle = @fopen($this->path, 'a+b');

            if ($handle === false) {
                throw new JournalException("Cannot open the journal [{$this->path}] for writing.");
            }

            try {
                $this->writeLines($handle, $lines);
            } finally {
                fclose($handle);
            }
        });
    }

    /**
     * Runs a callback holding the exclusive lock of this journal.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws JournalException
     */
    public function withLock(Closure $callback): mixed
    {
        return $this->holding($this->lockPath(), $callback);
    }

    /**
     * Runs a callback holding the compaction lock: only one compaction of this
     * journal at a time. Appends are not blocked by it; they only wait for the
     * append lock (withLock), which a compaction takes for a moment at the end.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws JournalException
     */
    public function withCompactionLock(Closure $callback): mixed
    {
        return $this->holding($this->path.'.compact.lock', $callback);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function holding(string $lockPath, Closure $callback): mixed
    {
        $this->ensureDirectory();

        $lock = @fopen($lockPath, 'c');

        if ($lock === false) {
            throw new JournalException("Cannot open the lock file [{$lockPath}].");
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new JournalException("Cannot lock the journal [{$this->path}].");
            }

            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $lines
     */
    private function writeLines($handle, array $lines): void
    {
        $prefix = $this->endsWithPartialLine($handle) ? "\n" : '';
        $data = $prefix.implode("\n", $lines)."\n";
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $result = @fwrite($handle, substr($data, $written));

            if ($result === false || $result === 0) {
                throw new JournalException("Cannot write to the journal [{$this->path}].");
            }

            $written += $result;
        }

        if (! fflush($handle)) {
            throw new JournalException("Cannot flush the journal [{$this->path}].");
        }

        if ($this->fsync && ! ($this->syncer)($handle)) {
            throw new JournalException("Cannot sync the journal [{$this->path}] to disk.");
        }
    }

    /**
     * A crashed writer may leave a line without its newline. The next line
     * must not be glued to it.
     *
     * @param  resource  $handle
     */
    private function endsWithPartialLine($handle): bool
    {
        $size = fstat($handle)['size'] ?? 0;

        if ($size === 0) {
            return false;
        }

        if (fseek($handle, -1, SEEK_END) !== 0) {
            throw new JournalException("Cannot inspect the journal [{$this->path}].");
        }

        $last = fread($handle, 1);

        fseek($handle, 0, SEEK_END);

        return $last !== "\n";
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new JournalException("Cannot create the journal directory [{$directory}].");
        }
    }
}
