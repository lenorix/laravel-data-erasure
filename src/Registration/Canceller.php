<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureCancelled;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Exceptions\BatchNotFoundException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelBatchException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelExecutedRequest;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;
use Lenorix\LaravelDataErasure\Exceptions\RequestNotFoundException;
use Lenorix\LaravelDataErasure\Journal\AppendResult;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use LogicException;
use Throwable;

/**
 * Cancels a pending request: journal first, then database, best effort.
 *
 * A cancellation is definitive. It is idempotent, and it is refused when the
 * request has already been executed.
 */
final readonly class Canceller
{
    public function __construct(
        private Journal $journal,
        private Dispatcher $events,
        private RequestLock $lock,
        private ErasureConfig $config,
    ) {}

    /**
     * @throws RequestNotFoundException
     * @throws CannotCancelExecutedRequest
     * @throws PersistenceFailedException when neither the journal nor the database hold the cancellation.
     */
    public function cancel(string $id): PersistenceResult
    {
        $id = strtolower($id);

        $changed = false;
        $defer = $this->insideTransaction();

        $result = $this->lock->run($id, function () use ($id, &$changed, $defer): PersistenceResult {
            $connection = (new ErasureRequest)->getConnection();

            return $connection->transaction(function () use ($id, &$changed, $defer): PersistenceResult {
                $request = ErasureRequest::withTrashed()->lockForUpdate()->find($id);

                if ($request === null) {
                    throw RequestNotFoundException::forId($id);
                }

                if ($request->group_id !== null) {
                    throw ForbiddenOperationException::make('Cancelling one request of a batch', 'Cancel the whole batch with LaravelDataErasure::batch($id)->cancel().');
                }

                $current = ErasureRecord::fromModel($request);

                if ($current->isCancelled() && ! $current->isExecuted()) {
                    return PersistenceResult::unchanged($current);
                }

                if ($current->isExecuted()) {
                    throw CannotCancelExecutedRequest::forRequest($id);
                }

                $changed = true;

                return $this->apply($request, $current, $defer);
            });
        });

        // Events go out once the transaction is committed: a listener that throws
        // cannot undo a cancellation that is already in the journal.
        if ($changed) {
            $this->report([$result]);
        }

        return $result;
    }

    /**
     * Cancels every request of a batch together, or none of them.
     *
     * Allowed only while no request was executed and until the safety margin
     * before the effective date, which leaves the executor no chance to start
     * a request while the batch is being cancelled. A batch that was left half
     * cancelled by a crash is completed whatever the margin.
     *
     * @throws BatchNotFoundException
     * @throws CannotCancelBatchException
     * @throws PersistenceFailedException
     */
    public function cancelBatch(string $groupId): BatchResult
    {
        $groupId = strtolower($groupId);

        $connection = (new ErasureRequest)->getConnection();

        $append = null;
        $cancelled = [];
        $unchanged = null;
        $databaseError = null;
        $defer = $this->insideTransaction();

        try {
            $connection->transaction(function () use ($groupId, $defer, &$append, &$cancelled, &$unchanged): void {
                $rows = ErasureRequest::withTrashed()->where('group_id', $groupId)->orderBy('id')->lockForUpdate()->get();

                if ($rows->isEmpty()) {
                    throw BatchNotFoundException::forId($groupId);
                }

                $records = array_values($rows->map(fn (ErasureRequest $row): ErasureRecord => ErasureRecord::fromModel($row))->all());

                foreach ($records as $record) {
                    if ($record->isExecuted()) {
                        throw CannotCancelBatchException::executed($groupId);
                    }
                }

                $pending = array_values($rows->filter(fn (ErasureRequest $row): bool => $row->deleted_at === null)->all());

                if ($pending === []) {
                    $unchanged = array_map(PersistenceResult::unchanged(...), $records);

                    return;
                }

                $now = CarbonImmutable::now('UTC')->setMicrosecond(0);

                if (count($pending) === count($records)) {
                    $first = $records[0]->effectiveAt;

                    foreach ($records as $record) {
                        $first = $record->effectiveAt->lessThan($first) ? $record->effectiveAt : $first;
                    }

                    $deadline = $first->subSeconds($this->config->batchCancelMarginSeconds());

                    if ($now->greaterThan($deadline)) {
                        throw CannotCancelBatchException::tooLate($groupId, $deadline);
                    }
                }

                $cancelled = array_map(
                    static fn (ErasureRequest $row): ErasureRecord => ErasureRecord::fromModel($row)->withState(null, $now, $row->created_at, $now),
                    $pending,
                );

                // Journal first, then the database. A database failure rolls the whole
                // batch back (not row by row: some engines abort the transaction).
                $append = $this->journal->appendAfterCommit(
                    $cancelled,
                    $this->connection(),
                    $defer,
                    fn (AppendResult $late) => $this->reportLateFailures($cancelled[0], $late),
                );

                foreach ($pending as $row) {
                    $row->cancelAt($now);
                }
            });
        } catch (BatchNotFoundException|CannotCancelBatchException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Before the journal was reached it is not a database failure but a refusal. And a
            // deferred journal line dies with the savepoint that failed: report it, do not hide it.
            if ($append === null || $append->deferred) {
                throw $exception;
            }

            $databaseError = $exception;
        }

        if ($unchanged !== null) {
            return new BatchResult($groupId, $unchanged);
        }

        if ($append === null) {
            throw new LogicException('A batch cancellation reached the end without writing the journal.');
        }

        $results = array_map(
            static fn (ErasureRecord $record): PersistenceResult => new PersistenceResult($record, $append->enabled, $append->destinations, $append->failures, $databaseError, $append->deferred),
            $cancelled,
        );

        $this->report($results);

        return new BatchResult($groupId, $results);
    }

    /**
     * Tells listeners what happened, after the database transaction is over, and
     * fails when a cancellation reached neither the journal nor the database.
     *
     * @param  list<PersistenceResult>  $results
     *
     * @throws PersistenceFailedException
     */
    private function report(array $results): void
    {
        $first = $results[0] ?? null;

        if ($first === null) {
            return;
        }

        foreach ($first->journalFailures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($first->record, $destination, $message));
        }

        foreach ($results as $result) {
            if ($result->databaseError !== null) {
                $this->events->dispatch(new ErasurePersistenceFailed($result->record, $result));
            }
        }

        foreach ($results as $result) {
            if ($result->lost()) {
                throw new PersistenceFailedException($result);
            }
        }

        foreach ($results as $result) {
            $this->events->dispatch(new ErasureCancelled($result->record, $result));
        }
    }

    private function apply(ErasureRequest $request, ErasureRecord $current, bool $defer): PersistenceResult
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        $cancelled = $current->withState(null, $now, $current->createdAt, $now);

        $append = $this->journal->appendAfterCommit(
            [$cancelled],
            $this->connection(),
            $defer,
            fn (AppendResult $late) => $this->reportLateFailures($cancelled, $late),
        );

        $databaseError = null;

        try {
            $request->cancelAt($now);
        } catch (Throwable $exception) {
            $databaseError = $exception;
        }

        return new PersistenceResult(
            $cancelled,
            $append->enabled,
            $append->destinations,
            $append->failures,
            $databaseError,
            $append->deferred,
        );
    }

    private function insideTransaction(): bool
    {
        return $this->connection()->transactionLevel() > 0;
    }

    private function connection(): Connection
    {
        return (new ErasureRequest)->getConnection();
    }

    private function reportLateFailures(ErasureRecord $record, AppendResult $late): void
    {
        foreach ($late->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($record, $destination, $message));
        }
    }
}
