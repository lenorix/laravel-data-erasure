<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

use Carbon\CarbonImmutable;
use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * Pure merge rule shared by journal reconstruction and source reconciliation.
 *
 * Applied field by field it is idempotent, commutative and associative, so the
 * result never depends on the order of lines or sources:
 *
 *  - executed_at: the most recent date (null is "unknown").
 *  - deleted_at:  the earliest date, a cancellation never disappears.
 *  - created_at:  the earliest date.
 *  - updated_at:  the most recent date.
 *
 * Representations with different identity fields are never merged.
 */
final class Reconciler
{
    /**
     * Merges $incoming into $existing. `changed` tells whether the result
     * differs from $existing.
     */
    public function merge(ErasureRecord $existing, ErasureRecord $incoming): MergeResult
    {
        $differing = $existing->differingIdentityFields($incoming);

        if ($differing !== []) {
            return MergeResult::conflict($differing);
        }

        $merged = $existing->withState(
            executedAt: self::latest($existing->executedAt, $incoming->executedAt),
            deletedAt: self::earliest($existing->deletedAt, $incoming->deletedAt),
            createdAt: self::earliest($existing->createdAt, $incoming->createdAt) ?? $existing->createdAt,
            updatedAt: self::latest($existing->updatedAt, $incoming->updatedAt) ?? $existing->updatedAt,
        );

        return MergeResult::merged($merged, ! $merged->equals($existing));
    }

    /**
     * Folds several representations of the same request into one.
     *
     * @param  iterable<ErasureRecord>  $records
     */
    public function mergeAll(iterable $records): ?MergeResult
    {
        $result = null;

        foreach ($records as $record) {
            if ($result === null) {
                $result = MergeResult::merged($record, false);

                continue;
            }

            if ($result->record === null) {
                return $result;
            }

            $result = $this->merge($result->record, $record);

            if ($result->hasConflict()) {
                return $result;
            }
        }

        return $result;
    }

    private static function latest(?CarbonImmutable $a, ?CarbonImmutable $b): ?CarbonImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return $b->greaterThan($a) ? $b : $a;
    }

    private static function earliest(?CarbonImmutable $a, ?CarbonImmutable $b): ?CarbonImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return $b->lessThan($a) ? $b : $a;
    }
}
