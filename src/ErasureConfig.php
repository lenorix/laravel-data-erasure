<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use Lenorix\LaravelDataErasure\Exceptions\InvalidConfigurationException;

/**
 * Typed, validated access to config/data-erasure.php.
 *
 * Values are read on every call so runtime changes (and tests) are honoured.
 */
final readonly class ErasureConfig
{
    public function __construct(
        private Repository $config,
        private FilesystemFactory $filesystems,
    ) {}

    /**
     * Connection that stores the erasure requests (null = Laravel default).
     */
    public function connectionName(): ?string
    {
        $value = $this->config->get('data-erasure.database.connection');

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidConfigurationException('data-erasure.database.connection must be a string or null.');
        }

        return $value;
    }

    public function tableName(): string
    {
        $value = $this->config->get('data-erasure.database.table', 'erasure_requests');

        if (! is_string($value) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value) !== 1) {
            throw new InvalidConfigurationException('data-erasure.database.table must be a valid table name.');
        }

        return $value;
    }

    public function journalEnabled(): bool
    {
        return (bool) $this->config->get('data-erasure.journal.enabled', true);
    }

    public function fsync(): bool
    {
        return (bool) $this->config->get('data-erasure.journal.fsync', true);
    }

    /**
     * Absolute file paths of every journal destination.
     *
     * @return list<string>
     */
    public function journalPaths(): array
    {
        $entries = $this->config->get('data-erasure.journal.paths', []);

        if (is_string($entries)) {
            $entries = [$entries];
        }

        if (! is_array($entries)) {
            throw new InvalidConfigurationException('data-erasure.journal.paths must be an array.');
        }

        $paths = [];

        foreach ($entries as $entry) {
            $path = $this->resolvePath($entry);

            if (! in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        if ($this->journalEnabled() && $paths === []) {
            throw new InvalidConfigurationException('The journal is enabled but data-erasure.journal.paths is empty.');
        }

        return $paths;
    }

    /**
     * Years to keep finished requests, or null when pruning is disabled.
     */
    public function retentionYears(): ?int
    {
        $value = $this->config->get('data-erasure.retention.years', 20);

        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 1) {
            throw new InvalidConfigurationException('data-erasure.retention.years must be a positive integer or null.');
        }

        return $value;
    }

    private function resolvePath(mixed $entry): string
    {
        if (is_string($entry) && $entry !== '') {
            return $entry;
        }

        if (is_array($entry) && isset($entry['disk'], $entry['path']) && is_string($entry['disk']) && is_string($entry['path'])) {
            return $this->resolveDiskPath($entry['disk'], $entry['path']);
        }

        throw new InvalidConfigurationException('Each data-erasure.journal.paths entry must be a path or a [disk, path] pair.');
    }

    private function resolveDiskPath(string $disk, string $path): string
    {
        $driver = $this->config->get("filesystems.disks.{$disk}.driver");

        if ($driver !== 'local') {
            throw new InvalidConfigurationException("Journal disk [{$disk}] must use the local driver.");
        }

        $filesystem = $this->filesystems->disk($disk);

        if (! $filesystem instanceof FilesystemAdapter) {
            throw new InvalidConfigurationException("Journal disk [{$disk}] is not a filesystem adapter.");
        }

        return $filesystem->path($path);
    }
}
