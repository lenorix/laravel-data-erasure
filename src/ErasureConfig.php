<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure;

use Illuminate\Contracts\Config\Repository;
use Lenorix\LaravelDataErasure\Exceptions\InvalidConfigurationException;

/**
 * Typed, validated access to config/data-erasure.php.
 *
 * Values are read on every call so runtime changes (and tests) are honoured.
 */
final readonly class ErasureConfig
{
    public function __construct(private Repository $config) {}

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
     * Absolute path of the journal file, or null when the journal is disabled.
     */
    public function journalPath(): ?string
    {
        if (! $this->journalEnabled()) {
            return null;
        }

        $path = $this->config->get('data-erasure.journal.path');

        if (! is_string($path) || $path === '') {
            throw new InvalidConfigurationException('The journal is enabled but data-erasure.journal.path is not a non-empty string.');
        }

        return $path;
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

    /**
     * Seconds before the effective date of a batch after which it can no longer be cancelled.
     */
    public function batchCancelMarginSeconds(): int
    {
        $value = $this->config->get('data-erasure.batches.cancel_margin_seconds', 5);

        if (! is_int($value) || $value < 0) {
            throw new InvalidConfigurationException('data-erasure.batches.cancel_margin_seconds must be an integer of 0 or more.');
        }

        return $value;
    }

    /**
     * Seconds a request stays locked while it is executed: longer than the slowest strategy.
     */
    public function executionLockSeconds(): int
    {
        $value = $this->config->get('data-erasure.execution.lock_seconds', 120);

        if (! is_int($value) || $value < 30) {
            throw new InvalidConfigurationException('data-erasure.execution.lock_seconds must be an integer of 30 or more.');
        }

        return $value;
    }

    /**
     * Days between the registration and the effective date when none is given.
     */
    public function defaultEffectiveDelayDays(): int
    {
        $value = $this->config->get('data-erasure.defaults.effective_delay_days', 7);

        if (! is_int($value) || $value < 0) {
            throw new InvalidConfigurationException('data-erasure.defaults.effective_delay_days must be an integer of 0 or more.');
        }

        return $value;
    }
}
