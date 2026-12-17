<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Retention;

use Carbon\CarbonImmutable;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * Decides when a finished request may be forgotten.
 *
 * Retention starts when a request reaches a final state, never at creation:
 * `deleted_at` for a cancelled request (even if it was also executed) and
 * `executed_at` for an executed one. Pending and scheduled requests never
 * expire. Expiry is computed on the fly from the current configuration.
 */
final readonly class RetentionPolicy
{
    public function __construct(private ErasureConfig $config) {}

    public function enabled(): bool
    {
        return $this->config->retentionYears() !== null;
    }

    /**
     * The moment the retention of the request starts, or null when it has not
     * reached a final state.
     */
    public function startsAt(ErasureRecord $record): ?CarbonImmutable
    {
        return $record->deletedAt ?? $record->executedAt;
    }

    /**
     * The moment the request becomes eligible for purge, or null when it never
     * expires automatically.
     */
    public function expiresAt(ErasureRecord $record): ?CarbonImmutable
    {
        $years = $this->config->retentionYears();
        $start = $this->startsAt($record);

        if ($years === null || $start === null) {
            return null;
        }

        return $start->addYears($years);
    }

    public function isExpired(ErasureRecord $record, ?CarbonImmutable $now = null): bool
    {
        $expiresAt = $this->expiresAt($record);

        return $expiresAt !== null && $expiresAt->lessThanOrEqualTo($now ?? CarbonImmutable::now('UTC'));
    }

    /**
     * Requests whose retention started before this moment are expired, or null
     * when pruning is disabled.
     */
    public function cutoff(?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $years = $this->config->retentionYears();

        return $years === null ? null : ($now ?? CarbonImmutable::now('UTC'))->subYearsNoOverflow($years)->setMicrosecond(0);
    }
}
