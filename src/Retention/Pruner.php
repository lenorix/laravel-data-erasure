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
use Lenorix\LaravelDataErasure\Support\ImportLock;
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
        private ImportLock $importLock,
    ) {}

    public function prune(bool $dryRun = false, ?CarbonImmutable $now = null): PruneResult
    {
        $result = new PruneResult;
        $result->dryRun = $dryRun;

        if ($this->importLock->held()) {
            $result->paused = true;

            return $result;
        }

        $now ??= CarbonImmutable::now();
        $cutoff = $this->policy->cutoff($now);

        if ($cutoff === null) {
            return $result;
        }

        $result->eligible = $this->eligible($cutoff)->count();

        // Requests whose journal line is kept although the table row looks expired: the
        // journal knows something the row does not, so the row must not be removed either.
        $retained = [];

        // The table rows of the requests of the bucket being judged, loaded in bulk.
        /** @var array<string, ErasureRecord> $rows */
        $rows = [];

        // A batch is forgotten as a unit: while any of its requests, in the table or only
        // in a journal, is not expired, none is. true = blocked.
        /** @var array<string, bool> $groups */
        $groups = [];

        $prime = function (array $groupIds) use ($cutoff, &$groups): void {
            /** @var list<string> $groupIds */
            $unknown = array_values(array_filter(array_unique($groupIds), fn (string $id): bool => ! isset($groups[$id])));

            foreach (array_chunk($unknown, 500) as $chunk) {
                $blockedIds = $this->blockedGroups($chunk, $cutoff);

                foreach ($chunk as $id) {
                    $groups[$id] = isset($blockedIds[$id]);
                }
            }
        };

        $blocked = function (?string $groupId) use (&$groups, $prime): bool {
            if ($groupId === null) {
                return false;
            }

            if (! isset($groups[$groupId])) {
                $prime([$groupId]);
            }

            return $groups[$groupId];
        };

        $prepare = function (array $records) use (&$rows, $prime): void {
            /** @var list<ErasureRecord> $records */
            $rows = [];

            foreach (array_chunk($records, 500) as $chunk) {
                $ids = array_map(static fn (ErasureRecord $record): string => $record->id, $chunk);

                foreach (ErasureRequest::withTrashed()->whereIn('id', $ids)->get() as $row) {
                    $rows[$row->id] = ErasureRecord::fromModel($row);
                }

                $prime(array_values(array_filter(array_map(static fn (ErasureRecord $record): ?string => $record->groupId, $chunk))));
            }
        };

        // Whether one request could be forgotten on its own: its table row is expired and so
        // is the merge of the row and the journal, which may know a later execution.
        $droppableAlone = function (ErasureRecord $folded) use ($now, &$rows): bool {
            $fromDatabase = $rows[$folded->id] ?? null;

            if ($fromDatabase === null) {
                return $this->policy->isExpired($folded, $now);
            }

            $merged = $this->reconciler->merge($fromDatabase, $folded)->record;

            return $merged !== null
                && $this->policy->isExpired($fromDatabase, $now)
                && $this->policy->isExpired($merged, $now);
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
                $this->compactor->preview($destination, $scan, $prepare);
            } catch (Throwable $exception) {
                $result->errors[] = "Journal [{$destination->path}] was not read: {$exception->getMessage()}";
            }
        }

        if (! $result->hasErrors() && $this->importLock->held()) {
            $result->paused = true;

            return $result;
        }

        if (! $result->hasErrors()) {
            foreach ($this->journal->destinations() as $destination) {
                try {
                    $compacted = $dryRun
                        ? $this->compactor->preview($destination, $expired, $prepare)
                        : $this->compactor->compact($destination, $expired, $this->config->fsync(), null, $prepare);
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

        /** @var array<string, bool> $groups */
        $result->deleted = $this->removeFromDatabase($cutoff, $retained, $prime, $groups, $dryRun, $result);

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
     * The batches among these ids that have some request not eligible for pruning yet.
     *
     * @param  list<string>  $groupIds
     * @return array<string, true>
     */
    private function blockedGroups(array $groupIds, CarbonImmutable $cutoff): array
    {
        $blocked = [];

        $ids = ErasureRequest::withTrashed()
            ->whereIn('group_id', $groupIds)
            ->whereNotIn('id', $this->eligible($cutoff)->select('id'))
            ->distinct()
            ->pluck('group_id');

        foreach ($ids as $id) {
            if (is_string($id)) {
                $blocked[$id] = true;
            }
        }

        return $blocked;
    }

    /**
     * Removes (or, in a dry run, counts) the rows that go: expired, not retained for
     * what only the journal knows, and not part of a batch that still has requests to keep.
     * It walks the table in pages, so memory does not grow with the number of rows.
     *
     * @param  array<string, true>  $retained
     * @param  callable(list<string>): void  $prime  Learns whether batches are blocked, in bulk.
     * @param  array<string, bool>  $groups  Verdict per batch (filled by $prime).
     */
    private function removeFromDatabase(CarbonImmutable $cutoff, array $retained, callable $prime, array &$groups, bool $dryRun, PruneResult $result): int
    {
        $count = 0;
        $page = [];

        foreach ($this->eligible($cutoff)->select(['id', 'group_id'])->lazyById(500, 'id') as $row) {
            $page[] = $row;

            if (count($page) === 500) {
                // An import may start meanwhile: what is left is removed by the next run.
                if ($this->importLock->held()) {
                    $result->paused = true;

                    return $count;
                }

                $count += $this->removePage($cutoff, $page, $retained, $prime, $groups, $dryRun);
                $page = [];
            }
        }

        return $page === [] ? $count : $count + $this->removePage($cutoff, $page, $retained, $prime, $groups, $dryRun);
    }

    /**
     * @param  list<ErasureRequest>  $page
     * @param  array<string, true>  $retained
     * @param  callable(list<string>): void  $prime
     * @param  array<string, bool>  $groups
     */
    private function removePage(CarbonImmutable $cutoff, array $page, array $retained, callable $prime, array &$groups, bool $dryRun): int
    {
        $prime(array_values(array_filter(array_map(static fn (ErasureRequest $row): ?string => $row->group_id, $page))));

        $ids = [];

        foreach ($page as $row) {
            if (! isset($retained[$row->id]) && ! ($row->group_id !== null && ($groups[$row->group_id] ?? false))) {
                $ids[] = $row->id;
            }
        }

        return $ids === [] ? 0 : $this->removeChunk($cutoff, $ids, $dryRun);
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
            function () use ($cutoff, $ids): int {
                $removed = $this->eligible($cutoff)->whereIn('id', $ids)->forceDelete();

                return is_int($removed) ? $removed : 0;
            },
        );
    }
}
