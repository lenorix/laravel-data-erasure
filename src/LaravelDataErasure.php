<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Execution\ExecutionSummary;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Registration\Batch;
use Lenorix\LaravelDataErasure\Registration\BatchBuilder;
use Lenorix\LaravelDataErasure\Registration\Canceller;
use Lenorix\LaravelDataErasure\Registration\ErasureBuilder;
use Lenorix\LaravelDataErasure\Registration\PersistenceResult;
use Lenorix\LaravelDataErasure\Registration\Registrar;

/**
 * Entry point of the package, exposed through the LaravelDataErasure facade.
 */
final class LaravelDataErasure
{
    public function __construct(
        private readonly Registrar $registrar,
        private readonly Canceller $canceller,
        private readonly Executor $executor,
        private readonly Repository $config,
    ) {}

    /**
     * Targets an Eloquent model instance: connection, table, key and morph alias
     * are taken from it.
     */
    public function model(Model $model): ErasureBuilder
    {
        $key = $model->getKey();

        if (! is_string($key) && ! is_int($key)) {
            throw InvalidErasureRecordException::because('The model has no key: save it before requesting its erasure.');
        }

        $builder = new ErasureBuilder(
            $this->registrar,
            $this->config,
            $model->getTable(),
            (string) Relation::getMorphAlias($model::class),
            $model->getKeyName(),
        );

        $connection = $model->getConnectionName();

        if ($connection !== null) {
            $builder->connection($connection);
        }

        return $builder->whereKey($key);
    }

    public function table(string $table): ErasureBuilder
    {
        return $this->container($table);
    }

    public function collection(string $collection): ErasureBuilder
    {
        return $this->container($collection);
    }

    public function container(string $container): ErasureBuilder
    {
        return new ErasureBuilder($this->registrar, $this->config, $container);
    }

    /**
     * Without an id, starts a batch: several operations that are one erasure
     * (one group id, one effective date). With the id of an existing batch,
     * gives access to its progress and its cancellation.
     *
     * @return ($id is null ? BatchBuilder : Batch)
     */
    public function batch(?string $id = null): BatchBuilder|Batch
    {
        return $id === null
            ? new BatchBuilder($this, $this->registrar, new ErasureConfig($this->config))
            : new Batch($id, $this->canceller);
    }

    /**
     * Cancels a pending request. Cancelling twice is harmless; an executed
     * request cannot be cancelled.
     */
    public function cancel(string $requestId): PersistenceResult
    {
        return $this->canceller->cancel($requestId);
    }

    /**
     * Executes one request now, with the same conditions as the scheduled processing.
     */
    public function execute(string $requestId): ExecutionSummary
    {
        return $this->executor->execute($requestId);
    }

    /**
     * Retries the persistence of a record keeping its ULID.
     */
    public function persist(ErasureRecord $record): PersistenceResult
    {
        return $this->registrar->persist($record);
    }
}
