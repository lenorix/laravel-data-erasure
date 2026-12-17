<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasurePruned;
use Lenorix\LaravelDataErasure\Journal\Compactor;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\Casts\UtcDateTime;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Throwable;

/**
 * Physically removes requests whose retention expired, from the journals and
 * from the database. This is not cancellation: a cancelled request is kept
 * (that is what stops an old journal from reactivating it) until it expires.
 *
 * Order: journals are compacted first and the database rows are removed only if
 * every journal was compacted, so a failure never leaves the work half done in a
 * way that loses information. The database removal rechecks eligibility, so a
 * request that gained a newer executed_at in the meantime is not removed.
 */
final readonly class Pruner
{
    public function __construct(
        private RetentionPolicy $policy,
        private Journal $journal,
        private Compactor $compactor,
        private ErasureConfig $config,
        private Dispatcher $events,
        private Reconciler $reconciler,
    ) {}

    public function prune(bool $dryRun = false, ?CarbonImmutable $now = null): PruneResult
    {
        $result = new PruneResult;
        $result->dryRun = $dryRun;
        $now ??= CarbonImmutable::now();
        $cutoff = $this->policy->cutoff($now);

        if ($cutoff === null) {
            return $result;
        }

        $result->eligible = $this->eligible($cutoff)->count();

        // Requests whose journal line is kept although the table row looks expired: the
        // journal knows something the row does not, so the row must not be removed either.
        $retained = [];

        // Whether one request could be forgotten on its own: its table row is expired and so
        // is the merge of the row and the journal, which may know a later execution.
        $droppableAlone = function (ErasureRecord $folded) use ($now): bool {
            $row = ErasureRequest::withTrashed()->find($folded->id);

            if ($row === null) {
                return $this->policy->isExpired($folded, $now);
            }

            $fromDatabase = ErasureRecord::fromModel($row);
            $merged = $this->reconciler->merge($fromDatabase, $folded)->record;

            return $merged !== null
                && $this->policy->isExpired($fromDatabase, $now)
                && $this->policy->isExpired($merged, $now);
        };

        // A batch is forgotten as a unit: while any of its requests, in the table or only
        // in a journal, is not expired, none is. true = blocked.
        $groups = [];
        $blocked = function (?string $groupId) use ($cutoff, &$groups): bool {
            return $groupId !== null && ($groups[$groupId] ??= $this->groupBlocked($groupId, $cutoff));
        };

        // The verdict of every batch is known before any line is dropped, so it cannot
        // depend on the order of the journal.
        $scan = function (ErasureRecord $folded) use ($droppableAlone, &$groups): bool {
            if ($folded->groupId !== null && ! $droppableAlone($folded)) {
                $groups[$folded->groupId] = true;
            }

            return false;
        };

        $expired = function (ErasureRecord $folded) use ($droppableAlone, &$retained, $blocked): bool {
            $drop = $droppableAlone($folded) && ! $blocked($folded->groupId);

            if (! $drop) {
                $retained[$folded->id] = true;
            }

            return $drop;
        };

        foreach ($this->journal->destinations() as $destination) {
            try {
                $this->compactor->preview($destination, $scan);
            } catch (Throwable $exception) {
                $result->errors[] = "Journal [{$destination->path}] was not read: {$exception->getMessage()}";
            }
        }

        if (! $result->hasErrors()) {
            foreach ($this->journal->destinations() as $destination) {
                try {
                    $compacted = $dryRun
                        ? $this->compactor->preview($destination, $expired)
                        : $this->compactor->compact($destination, $expired, $this->config->fsync());
                    $result->journalRemoved += $compacted->expired;
                    $result->journalsCompacted++;
                } catch (Throwable $exception) {
                    $result->errors[] = "Journal [{$destination->path}] was not compacted: {$exception->getMessage()}";
                }
            }
        }

        if ($result->hasErrors()) {
            $result->errors[] = $dryRun
                ? 'The database part was not counted because a journal could not be read as compaction does.'
                : 'Nothing was removed from the database because a journal could not be compacted.';

            return $result;
        }

        $result->deleted = $this->removeFromDatabase($cutoff, $retained, $blocked, $dryRun);

        if ($dryRun) {
            return $result;
        }

        $this->events->dispatch(new ErasurePruned($result->deleted));

        return $result;
    }

    /**
     * @return Builder<ErasureRequest>
     */
    private function eligible(CarbonImmutable $cutoff): Builder
    {
        $limit = $cutoff->utc()->format(UtcDateTime::STORAGE_FORMAT);

        return ErasureRequest::withTrashed()->where(function (Builder $query) use ($limit): void {
            $query->where(function (Builder $cancelled) use ($limit): void {
                $cancelled->whereNotNull('deleted_at')->where('deleted_at', '<=', $limit);
            })->orWhere(function (Builder $executed) use ($limit): void {
                $executed->whereNull('deleted_at')->whereNotNull('executed_at')->where('executed_at', '<=', $limit);
            });
        });
    }

    /**
     * True when some request of the batch is not eligible for pruning yet.
     */
    private function groupBlocked(string $groupId, CarbonImmutable $cutoff): bool
    {
        return ErasureRequest::withTrashed()
            ->where('group_id', $groupId)
            ->whereNotIn('id', $this->eligible($cutoff)->select('id'))
            ->exists();
    }

    /**
     * Removes (or, in a dry run, counts) the rows that go: expired, not retained for
     * what only the journal knows, and not part of a batch that still has requests to keep.
     * It walks the table in pages, so memory does not grow with the number of rows.
     *
     * @param  array<string, true>  $retained
     * @param  callable(?string): bool  $blocked
     */
    private function removeFromDatabase(CarbonImmutable $cutoff, array $retained, callable $blocked, bool $dryRun): int
    {
        $count = 0;
        $chunk = [];

        foreach ($this->eligible($cutoff)->select(['id', 'group_id'])->lazyById(500, 'id') as $row) {
            if (isset($retained[$row->id]) || $blocked($row->group_id)) {
                continue;
            }

            $chunk[] = $row->id;

            if (count($chunk) === 500) {
                $count += $this->removeChunk($cutoff, $chunk, $dryRun);
                $chunk = [];
            }
        }

        return $chunk === [] ? $count : $count + $this->removeChunk($cutoff, $chunk, $dryRun);
    }

    /**
     * @param  list<string>  $ids
     */
    private function removeChunk(CarbonImmutable $cutoff, array $ids, bool $dryRun): int
    {
        if ($dryRun) {
            return count($ids);
        }

        return ErasureRequest::withinPackageOperation(
            fn (): int => (int) $this->eligible($cutoff)->whereIn('id', $ids)->forceDelete(),
        );
    }
}
