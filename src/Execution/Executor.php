<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureExecuted;
use Lenorix\LaravelDataErasure\Events\ErasureFailed;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\Casts\UtcDateTime;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Registration\PersistenceResult;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Throwable;

/**
 * Applies requests, one at a time, under the lock of each request.
 *
 * Normal mode runs requests that are pending and effective. Replay mode
 * reapplies every effective, non-cancelled request regardless of executed_at,
 * because a restored backup may have brought the data back. A cancelled
 * request is never applied in either mode.
 */
final readonly class Executor
{
    public function __construct(
        private StrategyResolver $strategies,
        private Journal $journal,
        private Dispatcher $events,
        private RequestLock $lock,
        private ImportLock $importLock,
    ) {}

    /**
     * Executes every pending request whose effective date has been reached.
     */
    public function process(?CarbonImmutable $now = null): ExecutionSummary
    {
        return $this->run(ErasureExecutionMode::Normal, null, null, $now);
    }

    /**
     * Reapplies effective requests after a restore.
     *
     * @param  string|null  $connection  Only requests about this connection.
     * @param  CarbonImmutable|null  $since  Only requests not executed or executed at or after this date.
     */
    public function replay(?string $connection = null, ?CarbonImmutable $since = null, ?CarbonImmutable $now = null): ExecutionSummary
    {
        return $this->run(ErasureExecutionMode::Replay, $connection, $since, $now);
    }

    private function run(ErasureExecutionMode $mode, ?string $connection, ?CarbonImmutable $since, ?CarbonImmutable $now): ExecutionSummary
    {
        $summary = new ExecutionSummary;

        if ($this->importLock->held()) {
            $summary->paused = true;

            return $summary;
        }

        $now ??= $this->now();

        $ids = $this->select($mode, $connection, $since, $now)->lazyById(200, 'id');

        // The operations of a batch run in order (by ULID): one does not run while an earlier one
        // of its batch has not been executed. A batch is held back for the rest of this run by
        // anything but proof that the operation is executed: group => the operation that holds it.
        /** @var array<string, string> $blockedBy */
        $blockedBy = [];
        /** @var array<string, int> $waiting */
        $waiting = [];

        foreach ($ids as $request) {
            // An import may start while this run is going: stop before the next request.
            if ($this->importLock->held()) {
                $summary->paused = true;

                break;
            }

            $group = $request->group_id;

            if ($group !== null && isset($blockedBy[$group])) {
                $summary->waiting++;
                $waiting[$group] = ($waiting[$group] ?? 0) + 1;

                continue;
            }

            $executed = $this->attempt($request->id, $mode, $connection, $since, $now, $summary);

            if (! $executed && $group !== null) {
                $blockedBy[$group] = $request->id;
            }
        }

        foreach ($waiting as $group => $count) {
            $summary->warnings[] = "Batch {$group}: {$count} operation(s) wait for {$blockedBy[$group]}, which is not executed. They run in order, so they will be tried again once it is.";
        }

        return $summary;
    }

    /**
     * Requests worth trying. Eligibility is checked again under the lock.
     *
     * @return Builder<ErasureRequest>
     */
    private function select(ErasureExecutionMode $mode, ?string $connection, ?CarbonImmutable $since, CarbonImmutable $now): Builder
    {
        $query = ErasureRequest::query()
            ->where('effective_at', '<=', $now->utc()->format(UtcDateTime::STORAGE_FORMAT));

        if ($mode === ErasureExecutionMode::Normal) {
            return $query->whereNull('executed_at');
        }

        if ($connection !== null) {
            $query->where('connection', $connection);
        }

        if ($since !== null) {
            $query->where(function (Builder $inner) use ($since): void {
                $inner->whereNull('executed_at')
                    ->orWhere('executed_at', '>=', $since->utc()->format(UtcDateTime::STORAGE_FORMAT));
            });
        }

        return $query;
    }

    /**
     * @return bool Whether the request is known to be executed: only that lets the rest of its batch go on.
     */
    private function attempt(string $id, ErasureExecutionMode $mode, ?string $connection, ?CarbonImmutable $since, CarbonImmutable $now, ExecutionSummary $summary): bool
    {
        $summary->examined++;

        try {
            return $this->lock->run($id, fn (): bool => $this->attemptLocked($id, $mode, $connection, $since, $now, $summary));
        } catch (ConcurrencyException) {
            $summary->locked++;

            return false;
        }
    }

    private function attemptLocked(string $id, ErasureExecutionMode $mode, ?string $connection, ?CarbonImmutable $since, CarbonImmutable $now, ExecutionSummary $summary): bool
    {
        $row = ErasureRequest::withTrashed()->find($id);

        if ($row === null || $row->trashed() || ! $this->eligible($row, $mode, $connection, $since, $now)) {
            $summary->skipped++;

            // Another process executed it meanwhile: that is proof, in a normal run.
            return $mode === ErasureExecutionMode::Normal && $row !== null && ! $row->trashed() && $row->executed_at !== null;
        }

        // A batch with any cancelled request is cancelled as a whole.
        if ($row->group_id !== null && ErasureRequest::withTrashed()->where('group_id', $row->group_id)->whereNotNull('deleted_at')->exists()) {
            $summary->skipped++;

            return false;
        }

        $record = ErasureRecord::fromModel($row);

        try {
            $this->strategies->for($record->strategy)->execute($record, $mode);
        } catch (Throwable $exception) {
            $summary->failed++;
            $summary->failures[] = "{$id}: {$exception->getMessage()}";
            $this->events->dispatch(new ErasureFailed($record, $exception->getMessage(), $exception, $mode));

            return false;
        }

        $result = $this->record($row, $record, $now, $summary);

        if ($result->lost()) {
            $summary->failed++;
            $summary->failures[] = "{$id}: applied but the execution could not be recorded; it will be applied again.";
            $this->events->dispatch(new ErasureFailed($record, 'The execution could not be recorded.', $result->databaseError, $mode));

            return false;
        }

        $summary->executed++;
        $this->events->dispatch(new ErasureExecuted($result->record, $mode));

        return true;
    }

    private function eligible(ErasureRequest $row, ErasureExecutionMode $mode, ?string $connection, ?CarbonImmutable $since, CarbonImmutable $now): bool
    {
        if ($row->effective_at->greaterThan($now)) {
            return false;
        }

        if ($mode === ErasureExecutionMode::Normal) {
            return $row->executed_at === null;
        }

        if ($connection !== null && $row->connection !== $connection) {
            return false;
        }

        return $since === null || $row->executed_at === null || $row->executed_at->greaterThanOrEqualTo($since);
    }

    /**
     * Records the execution: journal first, then database, best effort.
     */
    private function record(ErasureRequest $row, ErasureRecord $record, CarbonImmutable $now, ExecutionSummary $summary): PersistenceResult
    {
        // The strategy may have taken long: the request can have been cancelled meanwhile (the
        // lock expired). The data is already erased, so the execution is recorded as it
        // happened, next to the cancellation, which prevails for a replay.
        $current = ErasureRequest::withTrashed()->find($row->id);
        $deletedAt = $current?->deleted_at !== null ? ErasureRecord::fromModel($current)->deletedAt : $record->deletedAt;

        if ($deletedAt !== null && $record->deletedAt === null) {
            $summary->warnings[] = "{$row->id}: it was cancelled while it was being executed; both are recorded and the cancellation prevails. Raise data-erasure.execution.lock_seconds above the longest strategy.";
        }

        $executedAt = $record->executedAt !== null && $record->executedAt->greaterThan($now) ? $record->executedAt : $now;
        $updated = $record->withState($executedAt, $deletedAt, $record->createdAt, $now);

        $append = $this->journal->append($updated);

        $databaseError = null;

        try {
            // On a fresh row under a row lock: never from the copy read before the strategy ran.
            ErasureRequest::withinPackageOperation(function () use ($row, $updated): void {
                $row->getConnection()->transaction(function () use ($row, $updated): void {
                    $fresh = ErasureRequest::withTrashed()->lockForUpdate()->find($row->id) ?? $row;
                    $fresh->forceFill(['executed_at' => $updated->executedAt, 'updated_at' => $updated->updatedAt])->save();
                });
            });
        } catch (Throwable $exception) {
            $databaseError = $exception;
        }

        $result = new PersistenceResult($updated, $append->enabled, $append->destinations, $append->failures, $databaseError);

        foreach ($append->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($updated, $destination, $message));
        }

        if ($databaseError !== null) {
            $this->events->dispatch(new ErasurePersistenceFailed($updated, $result));
        }

        return $result;
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->setMicrosecond(0);
    }
}
