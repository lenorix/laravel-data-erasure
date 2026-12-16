<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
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
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Support\RequestLock;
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

        return $this->lock->run($id, function () use ($id): PersistenceResult {
            $connection = (new ErasureRequest)->getConnection();

            return $connection->transaction(function () use ($id): PersistenceResult {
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

                return $this->apply($request, $current);
            });
        });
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

        return $connection->transaction(function () use ($groupId): BatchResult {
            $rows = ErasureRequest::withTrashed()->where('group_id', $groupId)->orderBy('id')->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                throw BatchNotFoundException::forId($groupId);
            }

            $records = $rows->map(fn (ErasureRequest $row): ErasureRecord => ErasureRecord::fromModel($row))->all();

            foreach ($records as $record) {
                if ($record->isExecuted()) {
                    throw CannotCancelBatchException::executed($groupId);
                }
            }

            $pending = $rows->filter(fn (ErasureRequest $row): bool => $row->deleted_at === null);

            if ($pending->isEmpty()) {
                return new BatchResult($groupId, array_values(array_map(PersistenceResult::unchanged(...), $records)));
            }

            $now = CarbonImmutable::now('UTC')->setMicrosecond(0);

            if ($pending->count() === $rows->count()) {
                $first = $records[0]->effectiveAt;

                foreach ($records as $record) {
                    $first = $record->effectiveAt->lessThan($first) ? $record->effectiveAt : $first;
                }

                $deadline = $first->subSeconds($this->config->batchCancelMarginSeconds());

                if ($now->greaterThan($deadline)) {
                    throw CannotCancelBatchException::tooLate($groupId, $deadline);
                }
            }

            return $this->applyBatch($groupId, array_values($pending->all()), $now);
        });
    }

    /**
     * @param  list<ErasureRequest>  $rows
     */
    private function applyBatch(string $groupId, array $rows, CarbonImmutable $now): BatchResult
    {
        $cancelled = array_map(
            static fn (ErasureRequest $row): ErasureRecord => ErasureRecord::fromModel($row)->withState(null, $now, $row->created_at, $now),
            $rows,
        );

        $append = $this->journal->appendMany($cancelled);

        $results = [];

        foreach ($rows as $index => $row) {
            $databaseError = null;

            try {
                $row->cancelAt($now);
            } catch (Throwable $exception) {
                $databaseError = $exception;
            }

            $results[] = new PersistenceResult($cancelled[$index], $append->enabled, $append->destinations, $append->failures, $databaseError);
        }

        foreach ($append->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($cancelled[0], $destination, $message));
        }

        foreach ($results as $result) {
            if ($result->databasePersisted() === false) {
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

        return new BatchResult($groupId, $results);
    }

    private function apply(ErasureRequest $request, ErasureRecord $current): PersistenceResult
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        $cancelled = $current->withState(null, $now, $current->createdAt, $now);

        $append = $this->journal->append($cancelled);

        $databaseError = null;

        try {
            $request->cancelAt($now);
        } catch (Throwable $exception) {
            $databaseError = $exception;
        }

        $result = new PersistenceResult(
            $cancelled,
            $append->enabled,
            $append->destinations,
            $append->failures,
            $databaseError,
        );

        foreach ($append->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($cancelled, $destination, $message));
        }

        if ($databaseError !== null) {
            $this->events->dispatch(new ErasurePersistenceFailed($cancelled, $result));
        }

        if ($result->lost()) {
            throw new PersistenceFailedException($result);
        }

        $this->events->dispatch(new ErasureCancelled($cancelled, $result));

        return $result;
    }
}
