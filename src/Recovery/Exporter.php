<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

/**
 * Streams every kept request (pending, scheduled, executed and cancelled) as
 * JSONL, in the same format as the journal, so it can be imported back as is.
 */
final readonly class Exporter
{
    public function __construct(private FilesystemFactory $filesystems) {}

    /**
     * Writes a local file atomically: a temporary file is renamed when complete,
     * so an existing export is replaced only by a complete one.
     *
     * @return int number of exported requests
     *
     * @throws JournalException
     */
    public function export(string $path): int
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new JournalException("Cannot create the export directory [{$directory}].");
        }

        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $handle = @fopen($temporary, 'wb');

        if ($handle === false) {
            throw new JournalException("Cannot write the export [{$temporary}].");
        }

        $count = 0;

        try {
            foreach (ErasureRequest::withTrashed()->lazyById(500) as $request) {
                if (fwrite($handle, ErasureRecord::fromModel($request)->toJsonLine()."\n") === false) {
                    throw new JournalException('Cannot write the export.');
                }

                $count++;
            }

            if (! fflush($handle) || ! fclose($handle)) {
                throw new JournalException('Cannot finish the export.');
            }

            $handle = null;

            if (! @rename($temporary, $path)) {
                throw new JournalException("Cannot move the export to [{$path}].");
            }
        } catch (\Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            @unlink($temporary);

            throw $exception;
        }

        return $count;
    }

    /**
     * Exports to any Laravel disk (for example the one used by the application backups).
     *
     * @return int number of exported requests
     */
    public function exportToDisk(string $disk, string $path): int
    {
        $temporary = tempnam(sys_get_temp_dir(), 'erasure-export-');

        if ($temporary === false) {
            throw new JournalException('Cannot create a temporary file for the export.');
        }

        try {
            $count = $this->export($temporary);
            $stream = fopen($temporary, 'rb');

            if ($stream === false || $this->filesystems->disk($disk)->put($path, $stream) === false) {
                throw new JournalException("Cannot write the export to disk [{$disk}].");
            }

            if (is_resource($stream)) {
                fclose($stream);
            }

            return $count;
        } finally {
            @unlink($temporary);
        }
    }
}
