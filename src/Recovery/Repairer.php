<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Recovery;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Journal\JournalDestination;
use Lenorix\LaravelDataErasure\Models\Casts\UtcDateTime;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Throwable;

/**
 * Completes, between the database and the journal, what a degraded write left on one side.
 *
 * It only looks at what changed recently: the window starts where the last pass that
 * finished without problems started (with a margin), or 24 hours back when there is no
 * such memory. A long outage therefore widens the window by itself. The pass runs when a
 * write was reported as degraded and, as a safety net, every few minutes. When nothing
 * changed in the window the cost is three indexed queries and a read of the end of the journal.
 */
final class Repairer
{
    public const INTERVAL_SECONDS = 300;

    public const MARGIN_SECONDS = 600;

    public const FALLBACK_HOURS = 24;

    /** The window never goes further back than this, however long the repair has been failing. */
    public const MAX_WINDOW_DAYS = 7;

    /** Requests and journal lines read in one pass: a bound on memory. */
    public const MAX_EXAMINED = 50_000;

    /** A pass gives up after this many failed repairs: a poison request must not use it all. */
    public const MAX_FAILURES = 100;

    private const RUNNING = 'laravel-data-erasure:repair:running';

    public const MAX_WRITES = 500;

    private const NEEDED = 'laravel-data-erasure:repair:needed';

    private const LAST_RUN = 'laravel-data-erasure:repair:last-run';

    private const WATERMARK = 'laravel-data-erasure:repair:watermark';

    private const STATE_SECONDS = 604800;

    public function __construct(
        private readonly Journal $journal,
        private readonly Reconciler $reconciler,
        private readonly RetentionPolicy $retention,
        private readonly RequestLock $lock,
        private readonly ImportLock $importLock,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * A write was left degraded: the next pass runs without waiting for its turn.
     */
    public function markNeeded(): void
    {
        try {
            $this->cache->store()->put(self::NEEDED, true, self::STATE_SECONDS);
        } catch (Throwable) {
            // The cache is not available: the periodic pass will find it.
        }
    }

    public function due(?CarbonImmutable $now = null): bool
    {
        $now ??= $this->now();

        try {
            $store = $this->cache->store();

            if ($store->has(self::NEEDED)) {
                return true;
            }

            $last = $store->get(self::LAST_RUN);
        } catch (Throwable) {
            return true;
        }

        $at = is_string($last) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $last, 'UTC') : null;

        return $at === null || $at->addSeconds(self::INTERVAL_SECONDS)->lessThanOrEqualTo($now);
    }

    /**
     * Runs a pass when it is due. Null when it was not.
     */
    public function runIfDue(?CarbonImmutable $now = null): ?RepairResult
    {
        return $this->due($now) ? $this->repair($now) : null;
    }

    public function repair(?CarbonImmutable $now = null): RepairResult
    {
        $result = new RepairResult;
        $now ??= $this->now();

        try {
            $destinations = $this->journal->destinations();
        } catch (Throwable $exception) {
            $result->skipped = true;
            $result->messages[] = "The journal is not configured: {$exception->getMessage()}";

            return $result;
        }

        if ($destinations === [] || $this->importLock->held()) {
            $result->skipped = true;

            return $result;
        }

        $running = $this->acquire();

        if ($running === false) {
            $result->skipped = true; // another pass is running: it does the same work

            return $result;
        }

        $since = $this->windowStart($now);
        $this->forget(self::NEEDED);

        try {
            $this->compare($destinations, $since, $result);
        } catch (Throwable $exception) {
            $result->failed++;
            $result->messages[] = "The repair stopped: {$exception->getMessage()}";
        } finally {
            $running?->release();
        }

        $this->remember(self::LAST_RUN, $now);

        if ($result->complete()) {
            $this->remember(self::WATERMARK, $now);
        } else {
            $this->markNeeded();
        }

        return $result;
    }

    /**
     * Two passes at once would only append the same lines twice. False when another one runs;
     * null when the cache has no locks (then it is not prevented, only wasteful).
     */
    private function acquire(): Lock|false|null
    {
        try {
            $store = $this->cache->store()->getStore();

            if (! $store instanceof LockProvider) {
                return null;
            }

            $lock = $store->lock(self::RUNNING, 600);

            return $lock->get() ? $lock : false;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<JournalDestination>  $destinations
     */
    private function compare(array $destinations, CarbonImmutable $since, RepairResult $result): void
    {
        /** @var array<string, ErasureRecord> $database */
        $database = $this->recentInDatabase($since, $result);

        /** @var array<int, array<string, ErasureRecord>> $folds */
        $folds = [];
        /** @var array<string, true> $conflicted */
        $conflicted = [];
        /** @var array<int, true> $unreadable */
        $unreadable = [];

        foreach ($destinations as $index => $destination) {
            try {
                $folds[$index] = $this->recentInJournal($destination, $since, $conflicted, $result);
            } catch (Throwable $exception) {
                $folds[$index] = [];
                $unreadable[$index] = true; // not knowing what it holds, nothing is appended to it
                $result->failed++;
                $result->messages[] = "Journal [{$destination->path}] was not read: {$exception->getMessage()}";
            }
        }

        $ids = $database;

        foreach ($folds as $fold) {
            foreach ($fold as $id => $record) {
                // The journal read may reach back further than the window (old lines among
                // the recent ones): only what changed in the window is compared.
                if ($record->updatedAt->greaterThanOrEqualTo($since)) {
                    $ids[$id] ??= null;
                }
            }
        }

        $missing = array_keys(array_filter($ids, static fn (?ErasureRecord $record): bool => $record === null));

        foreach (array_chunk($missing, 500) as $chunk) {
            foreach (ErasureRequest::withTrashed()->whereIn('id', $chunk)->get() as $row) {
                $ids[$row->id] = ErasureRecord::fromModel($row);
            }
        }

        $writes = 0;

        foreach ($ids as $id => $existing) {
            $id = (string) $id;
            $result->examined++;

            if (isset($conflicted[$id])) {
                continue;
            }

            $final = $this->mergedState($existing, $folds, $id);

            if ($final === null) {
                $result->conflicts++;
                $result->messages[] = "Request {$id} has different identities in the database and the journal: it is not repaired. Check it with erasure:import.";

                continue;
            }

            $databaseNeeds = $existing === null || ! $final->equals($existing);

            if ($existing === null && $this->retention->isExpired($final)) {
                continue;
            }

            $journalNeeds = [];

            foreach ($destinations as $index => $destination) {
                if (isset($unreadable[$index])) {
                    continue;
                }

                if (! isset($folds[$index][$id]) || ! $folds[$index][$id]->equals($final)) {
                    $journalNeeds[$index] = $destination;
                }
            }

            if (! $databaseNeeds && $journalNeeds === []) {
                continue;
            }

            if ($writes >= self::MAX_WRITES) {
                $result->capped = true;

                break;
            }

            if ($result->failed >= self::MAX_FAILURES) {
                $result->messages[] = 'Too many failed repairs in one pass: it stops here and tries again at the next run.';

                break;
            }

            $failedBefore = $result->failed;
            $this->repairOne($id, $folds, $journalNeeds, $databaseNeeds, $result);

            if ($result->failed === $failedBefore) {
                $writes++; // only repairs that worked count against the limit
            }
        }
    }

    /**
     * @param  array<int, array<string, ErasureRecord>>  $folds
     * @param  array<int, JournalDestination>  $journalNeeds
     */
    private function repairOne(string $id, array $folds, array $journalNeeds, bool $databaseNeeds, RepairResult $result): void
    {
        try {
            $this->lock->run($id, function () use ($id, $folds, $journalNeeds, $databaseNeeds, $result): void {
                $final = null;

                (new ErasureRequest)->getConnection()->transaction(function () use ($id, $folds, $databaseNeeds, $result, &$final): void {
                    $row = ErasureRequest::withTrashed()->lockForUpdate()->find($id);
                    $existing = $row === null ? null : ErasureRecord::fromModel($row);
                    $final = $this->mergedState($existing, $folds, $id);

                    if ($final === null) {
                        throw new \RuntimeException('different identities');
                    }

                    if (! $databaseNeeds || ($existing !== null && $final->equals($existing))) {
                        return;
                    }

                    if ($existing === null) {
                        ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->forceCreate($final->toModelAttributes()));
                    } else {
                        ErasureRequest::withinPackageOperation(function () use ($row, $final): void {
                            $row?->forceFill([
                                'executed_at' => $final->executedAt,
                                'deleted_at' => $final->deletedAt,
                                'created_at' => $final->createdAt,
                                'updated_at' => $final->updatedAt,
                            ])->save();
                        });
                    }

                    $result->database++;
                });

                if ($final === null) {
                    return;
                }

                foreach ($journalNeeds as $destination) {
                    $destination->file->append($final->toJsonLine());
                    $result->journal++;
                }
            });
        } catch (Throwable $exception) {
            $result->failed++;
            $result->messages[] = "Request {$id} could not be repaired: {$exception->getMessage()}";
        }
    }

    /**
     * @param  array<int, array<string, ErasureRecord>>  $folds
     */
    private function mergedState(?ErasureRecord $existing, array $folds, string $id): ?ErasureRecord
    {
        $representations = $existing === null ? [] : [$existing];

        foreach ($folds as $fold) {
            if (isset($fold[$id])) {
                $representations[] = $fold[$id];
            }
        }

        $merge = $this->reconciler->mergeAll($representations);

        return $merge?->record;
    }

    /**
     * What changed in the database in the window: created, executed or cancelled.
     *
     * @return array<string, ErasureRecord>
     */
    private function recentInDatabase(CarbonImmutable $since, RepairResult $result): array
    {
        $format = $since->utc()->format(UtcDateTime::STORAGE_FORMAT);
        $records = [];

        $queries = [
            ErasureRequest::withTrashed()->where('id', '>=', $this->firstIdAt($since)),
            ErasureRequest::withTrashed()->where('executed_at', '>=', $format),
            ErasureRequest::withTrashed()->where('deleted_at', '>=', $format),
        ];

        foreach ($queries as $query) {
            foreach ($query->lazyById(500, 'id') as $row) {
                if (count($records) >= self::MAX_EXAMINED && ! isset($records[$row->id])) {
                    $result->capped = true; // memory is bounded: the rest waits for a later pass

                    break;
                }

                $records[$row->id] = ErasureRecord::fromModel($row);
            }
        }

        return $records;
    }

    /**
     * The recent end of a journal, folded to one record per request.
     *
     * @param  array<string, true>  $conflicted
     * @return array<string, ErasureRecord>
     */
    private function recentInJournal(JournalDestination $destination, CarbonImmutable $since, array &$conflicted, RepairResult $result): array
    {
        $reader = $destination->reader;

        if (! $reader->exists()) {
            return [];
        }

        $offset = $reader->offsetOfRecent(static fn (ErasureRecord $record): bool => $record->updatedAt->lessThan($since));
        $fold = [];

        $read = 0;

        foreach ($reader->lines($reader->completeSize(), $offset) as $line) {
            if (++$read > self::MAX_EXAMINED * 4) {
                $result->capped = true; // memory is bounded

                break;
            }

            $record = $line->record;

            if ($record === null || isset($conflicted[$record->id])) {
                continue;
            }

            if (! isset($fold[$record->id])) {
                $fold[$record->id] = $record;

                continue;
            }

            $merge = $this->reconciler->merge($fold[$record->id], $record);

            if ($merge->record === null) {
                $conflicted[$record->id] = true;
                unset($fold[$record->id]);

                continue;
            }

            $fold[$record->id] = $merge->record;
        }

        return $fold;
    }

    /**
     * The smallest ULID a request created at that moment can have.
     */
    private function firstIdAt(CarbonImmutable $at): string
    {
        $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
        $milliseconds = max(0, $at->getTimestamp()) * 1000;
        $time = '';

        for ($i = 0; $i < 10; $i++) {
            $time = $alphabet[$milliseconds % 32].$time;
            $milliseconds = intdiv($milliseconds, 32);
        }

        return $time.str_repeat('0', 16);
    }

    private function windowStart(CarbonImmutable $now): CarbonImmutable
    {
        try {
            $mark = $this->cache->store()->get(self::WATERMARK);
        } catch (Throwable) {
            $mark = null;
        }

        $at = is_string($mark) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $mark, 'UTC') : null;
        $start = $at instanceof CarbonImmutable ? $at : $now->subHours(self::FALLBACK_HOURS);
        $oldest = $now->subDays(self::MAX_WINDOW_DAYS);

        return ($start->lessThan($oldest) ? $oldest : $start)->subSeconds(self::MARGIN_SECONDS);
    }

    private function remember(string $key, CarbonImmutable $at): void
    {
        try {
            $this->cache->store()->put($key, $at->utc()->format('Y-m-d\TH:i:s\Z'), self::STATE_SECONDS);
        } catch (Throwable) {
            // Without memory the next pass looks 24 hours back: slower, not wrong.
        }
    }

    private function forget(string $key): void
    {
        try {
            $this->cache->store()->forget($key);
        } catch (Throwable) {
        }
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->setMicrosecond(0);
    }
}
