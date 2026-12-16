<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureCancelled;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelExecutedRequest;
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
