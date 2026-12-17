<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Events\ErasureRegistered;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;
use Lenorix\LaravelDataErasure\Journal\AppendResult;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Throwable;

/**
 * Persists a new request: journal first, then database, best effort.
 *
 * There is no transaction shared by both. One side failing never discards the
 * other; only when both fail is an exception thrown.
 */
final readonly class Registrar
{
    public function __construct(private Journal $journal, private Dispatcher $events) {}

    /**
     * @throws PersistenceFailedException when neither the journal nor the database hold the request.
     */
    public function register(ErasureRecord $record): PersistenceResult
    {
        $result = $this->persist($record);

        if (! $result->lost()) {
            $this->events->dispatch(new ErasureRegistered($record, $result));
        }

        return $result;
    }

    /**
     * Writes a record again keeping its ULID: the way to retry a degraded
     * registration. Safe to call repeatedly.
     *
     * @throws PersistenceFailedException
     */
    public function persist(ErasureRecord $record): PersistenceResult
    {
        $this->assertRetryable($record);
        $this->assertSameIdentityAsStored($record);

        $connection = $this->connection();

        $append = $this->journal->appendAfterCommit(
            [$record],
            $connection,
            $connection !== null && $connection->transactionLevel() > 0,
            fn (AppendResult $late) => $this->reportLateFailures($record, $late),
        );

        $databaseError = null;

        try {
            $this->storeInDatabase($record);
        } catch (Throwable $exception) {
            $databaseError = $exception;
        }

        $result = new PersistenceResult(
            $record,
            $append->enabled,
            $append->destinations,
            $append->failures,
            $databaseError,
            $append->deferred,
        );

        foreach ($append->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($record, $destination, $message));
        }

        if ($databaseError !== null || $result->lost()) {
            $this->events->dispatch(new ErasurePersistenceFailed($record, $result));
        }

        if ($result->lost()) {
            throw new PersistenceFailedException($result);
        }

        return $result;
    }

    /**
     * Writes the requests of one batch together: one append to the journal, in
     * order, and one transaction in the database.
     *
     * @param  list<ErasureRecord>  $records
     *
     * @throws PersistenceFailedException when neither the journal nor the database hold the batch.
     */
    public function registerBatch(string $groupId, array $records): BatchResult
    {
        $connection = $this->connection();

        $append = $this->journal->appendAfterCommit(
            $records,
            $connection,
            $connection !== null && $connection->transactionLevel() > 0,
            fn (AppendResult $late) => $this->reportLateFailures($records[0], $late),
        );

        $databaseError = null;

        try {
            (new ErasureRequest)->getConnection()->transaction(function () use ($records): void {
                foreach ($records as $record) {
                    $this->storeInDatabase($record);
                }
            });
        } catch (Throwable $exception) {
            $databaseError = $exception;
        }

        $results = array_map(
            static fn (ErasureRecord $record): PersistenceResult => new PersistenceResult($record, $append->enabled, $append->destinations, $append->failures, $databaseError, $append->deferred),
            $records,
        );

        $first = $results[0];

        foreach ($append->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($first->record, $destination, $message));
        }

        if ($databaseError !== null || $first->lost()) {
            $this->events->dispatch(new ErasurePersistenceFailed($first->record, $first));
        }

        if ($first->lost()) {
            throw new PersistenceFailedException($first);
        }

        foreach ($results as $result) {
            $this->events->dispatch(new ErasureRegistered($result->record, $result));
        }

        return new BatchResult($groupId, $results);
    }

    /**
     * The connection of the table, or null when it cannot be resolved (the database
     * write will then fail on its own and be reported as such).
     */
    private function connection(): ?Connection
    {
        try {
            $connection = (new ErasureRequest)->getConnection();
        } catch (Throwable) {
            return null;
        }

        return $connection instanceof Connection ? $connection : null;
    }

    /**
     * A journal write that waited for a commit failed afterwards.
     */
    private function reportLateFailures(ErasureRecord $record, AppendResult $late): void
    {
        foreach ($late->failures as $destination => $message) {
            $this->events->dispatch(new ErasureJournalFailed($record, $destination, $message));
        }
    }

    /**
     * Only a request as it was registered can be written again: never one that already
     * carries an execution or a cancellation, nor a new member of a batch that exists.
     */
    private function assertRetryable(ErasureRecord $record): void
    {
        if ($record->executedAt !== null || $record->deletedAt !== null) {
            throw InvalidErasureRecordException::because('Only a request as it was registered can be persisted: executions and cancellations are recorded by the package.');
        }

        if ($record->groupId === null) {
            return;
        }

        try {
            $known = ErasureRequest::withTrashed()->whereKey($record->id)->exists();
            $batchExists = ErasureRequest::withTrashed()->where('group_id', $record->groupId)->exists();
        } catch (Throwable) {
            return; // The database is unavailable: persist() exists to survive that.
        }

        if (! $known && $batchExists) {
            throw InvalidErasureRecordException::because("Batch {$record->groupId} is closed: it cannot get new requests.");
        }
    }

    /**
     * Retrying with an ULID that already exists must be the same request: appending a
     * different one to the journal would create an identity conflict on the next import.
     */
    private function assertSameIdentityAsStored(ErasureRecord $record): void
    {
        try {
            $existing = ErasureRequest::withTrashed()->find($record->id);
        } catch (Throwable) {
            return; // The database is unavailable: persist() exists to survive that.
        }

        if ($existing !== null && ! ErasureRecord::fromModel($existing)->hasSameIdentityAs($record)) {
            throw InvalidErasureRecordException::because("Request {$record->id} already exists with a different identity.");
        }
    }

    private function storeInDatabase(ErasureRecord $record): void
    {
        $existing = ErasureRequest::withTrashed()->find($record->id);

        if ($existing !== null) {
            return;
        }

        ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->forceCreate($record->toModelAttributes()));
    }
}
