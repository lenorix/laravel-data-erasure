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
use Lenorix\LaravelDataErasure\Exceptions\BatchNotFoundException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelBatchException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelExecutedRequest;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\RequestNotFoundException;
use Lenorix\LaravelDataErasure\Journal\AppendResult;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use LogicException;
use Throwable;

/**
 * Cancels a pending request: the database first, then the journal.
 *
 * The database decides what is executed, so a cancellation must be there before it can
 * exist anywhere else: if the database fails nothing is written at all, and if the journal
 * fails afterwards the cancellation stands and the repair completes the journal.
 *
 * A cancellation is definitive. It is idempotent, and it is refused when the
 * request has already been executed.
 *
 * Inside a transaction of the application it only takes effect when that transaction
 * commits; the journal line and the events wait for the commit too.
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
     * @throws ForbiddenOperationException
     * @throws ConcurrencyException when another process is working on the request.
     * @throws Throwable when the database fails (nothing was written to the journal either) or a listener throws.
     */
    public function cancel(string $id): PersistenceResult
    {
        $id = strtolower($id);

        $changed = false;
        $defer = $this->insideTransaction();

        $result = $this->lock->run($id, function () use ($id, &$changed, $defer): PersistenceResult {
            $connection = $this->connection();

            // The database first: it decides what is executed. A failure here throws and
            // nothing was written anywhere, so a cancellation never exists only in the journal.
            $outcome = $connection->transaction(function () use ($id): PersistenceResult|ErasureRecord {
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

                $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
                $request->cancelAt($now);

                return $current->withState(null, $now, $current->createdAt, $now);
            });

            if ($outcome instanceof PersistenceResult) {
                return $outcome;
            }

            $changed = true;

            // The journal after the commit (or after the application's own commit): a crash
            // between both leaves the cancellation in the database, where the executor looks,
            // and the repair completes the journal.
            $append = $this->journal->appendAfterCommit(
                [$outcome],
                $connection,
                $defer,
                fn (AppendResult $late) => $this->reportLateFailures($outcome, $late),
            );

            return new PersistenceResult($outcome, $append->enabled, $append->destinations, $append->failures, null, $append->deferred);
        });

        if ($changed) {
            $this->announce([$result], $defer);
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
     * @throws Throwable when the database fails (the whole batch is left as it was and nothing was written to the journal) or a listener throws.
     */
    public function cancelBatch(string $groupId): BatchResult
    {
        $groupId = strtolower($groupId);

        $connection = $this->connection();

        $cancelled = [];
        $unchanged = null;
        $defer = $this->insideTransaction();

        // The database first, all or nothing: any failure rolls the whole batch back (not row by
        // row: some engines abort the transaction) and nothing was written to the journal.
        $connection->transaction(function () use ($groupId, &$cancelled, &$unchanged): void {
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

            foreach ($pending as $row) {
                $row->cancelAt($now);
            }
        });

        if ($unchanged !== null) {
            return new BatchResult($groupId, $unchanged);
        }

        if ($cancelled === []) {
            throw new LogicException('A batch cancellation reached the end without cancelling anything.');
        }

        // The journal after the commit, in order and as one write.
        $append = $this->journal->appendAfterCommit(
            $cancelled,
            $connection,
            $defer,
            fn (AppendResult $late) => $this->reportLateFailures($cancelled[0], $late),
        );

        $results = array_map(
            static fn (ErasureRecord $record): PersistenceResult => new PersistenceResult($record, $append->enabled, $append->destinations, $append->failures, null, $append->deferred),
            $cancelled,
        );

        $this->announce($results, $defer);

        return new BatchResult($groupId, $results);
    }

    /**
     * Tells listeners what happened, once the cancellation really took place: right away, or
     * when the application's transaction commits (never if it rolls back). Every event is
     * dispatched even if a listener throws; the first exception is then thrown to the caller,
     * or reported when it can no longer reach one (the commit of the application).
     *
     * @param  list<PersistenceResult>  $results
     */
    private function announce(array $results, bool $afterCommit): void
    {
        if ($results === []) {
            return;
        }

        if ($afterCommit) {
            $this->connection()->afterCommit(fn () => $this->dispatchAll($results, true));

            return;
        }

        $this->dispatchAll($results, false);
    }

    /**
     * @param  list<PersistenceResult>  $results
     */
    private function dispatchAll(array $results, bool $swallow): void
    {
        $events = [];

        foreach ($results[0]->journalFailures as $destination => $message) {
            $events[] = new ErasureJournalFailed($results[0]->record, $destination, $message);
        }

        foreach ($results as $result) {
            $events[] = new ErasureCancelled($result->record, $result);
        }

        $first = null;

        foreach ($events as $event) {
            try {
                $this->events->dispatch($event);
            } catch (Throwable $exception) {
                $first ??= $exception;
            }
        }

        if ($first === null) {
            return;
        }

        if ($swallow) {
            report($first);

            return;
        }

        throw $first;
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
            try {
                $this->events->dispatch(new ErasureJournalFailed($record, $destination, $message));
            } catch (Throwable $exception) {
                report($exception); // it runs inside the commit of the application: nobody to throw to
            }
        }
    }
}
