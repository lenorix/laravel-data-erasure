<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;

/**
 * Fluent description of one erasure request.
 *
 * delete(), redact() and custom() only choose the strategy. Nothing is
 * persisted, and nothing is erased, until register() is called.
 */
final class ErasureBuilder
{
    private ?string $connection = null;

    private ?string $recordId = null;

    private ErasureStrategy $strategy = ErasureStrategy::Custom;

    /** @var array<string, mixed>|null */
    private ?array $columns = null;

    private ?DateTimeInterface $effectiveAt = null;

    private bool $inBatch = false;

    public function __construct(
        private readonly Registrar $registrar,
        private readonly Repository $config,
        private readonly string $container,
        private ?string $model = null,
        private string $keyName = 'id',
    ) {}

    public function connection(string $connection): self
    {
        $this->connection = $connection;

        return $this;
    }

    /**
     * Sets the key of the affected record. For tables the column defaults to `id`.
     */
    public function whereKey(string|int $value, ?string $column = null): self
    {
        $this->recordId = (string) $value;

        if ($column !== null) {
            $this->keyName = $column;
        }

        return $this;
    }

    public function effectiveAt(DateTimeInterface|string $date): self
    {
        if ($this->inBatch) {
            throw InvalidErasureRecordException::because('The effective date of a batch is set on the batch, not on its operations.');
        }

        $this->effectiveAt = CarbonImmutable::parse($date);

        return $this;
    }

    public function delete(): self
    {
        $this->strategy = ErasureStrategy::Delete;
        $this->columns = null;

        return $this;
    }

    /**
     * @param  array<string, scalar|null>  $columns  column => replacement value
     */
    public function redact(array $columns): self
    {
        $this->strategy = ErasureStrategy::Redact;
        $this->columns = $columns;

        return $this;
    }

    public function custom(): self
    {
        $this->strategy = ErasureStrategy::Custom;
        $this->columns = null;

        return $this;
    }

    /**
     * Builds the record without persisting it.
     *
     * @throws InvalidErasureRecordException
     */
    public function toRecord(): ErasureRecord
    {
        return $this->build(null, null);
    }

    /**
     * Marks the builder as an operation of a batch: it can no longer be
     * registered or scheduled on its own.
     *
     * @internal
     */
    public function markAsBatched(): self
    {
        if ($this->effectiveAt !== null) {
            throw InvalidErasureRecordException::because('The effective date of a batch is set on the batch, not on its operations.');
        }

        $this->inBatch = true;

        return $this;
    }

    /**
     * Builds the record of one operation of a batch.
     *
     * @internal
     */
    public function toBatchRecord(string $groupId, CarbonImmutable $effectiveAt): ErasureRecord
    {
        return $this->build($groupId, $effectiveAt);
    }

    private function build(?string $groupId, ?CarbonImmutable $batchEffectiveAt): ErasureRecord
    {
        if ($this->recordId === null) {
            throw InvalidErasureRecordException::because('The affected record is missing: call whereKey() or use model().');
        }

        $connection = $this->resolveConnection();
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);

        return ErasureRecord::make(
            id: strtolower((string) Str::ulid()),
            connection: $connection,
            container: $this->container,
            model: $this->model,
            recordId: $this->recordId,
            strategy: $this->strategy,
            payload: $this->payload(),
            effectiveAt: $batchEffectiveAt ?? $this->effectiveAt ?? $now->addDays((new ErasureConfig($this->config))->defaultEffectiveDelayDays()),
            executedAt: null,
            createdAt: $now,
            updatedAt: $now,
            deletedAt: null,
            groupId: $groupId,
        );
    }

    /**
     * Persists the request in the journal and the database.
     *
     * @throws PersistenceFailedException
     */
    public function register(): PersistenceResult
    {
        if ($this->inBatch) {
            throw InvalidErasureRecordException::because('This operation belongs to a batch: register the batch, not the operation.');
        }

        return $this->registrar->register($this->toRecord());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function payload(): ?array
    {
        return match ($this->strategy) {
            ErasureStrategy::Custom => null,
            ErasureStrategy::Delete => ['key' => $this->keyName],
            ErasureStrategy::Redact => ['key' => $this->keyName, 'columns' => $this->columns],
        };
    }

    /**
     * The target connection is always stored explicitly, so changing Laravel's
     * default connection later does not change where existing requests point.
     */
    private function resolveConnection(): string
    {
        $name = $this->connection ?? $this->config->get('database.default');

        if (! is_string($name) || $name === '') {
            throw InvalidErasureRecordException::because('The connection of the affected record cannot be resolved.');
        }

        if ($this->config->get("database.connections.{$name}") === null) {
            throw InvalidErasureRecordException::because("The connection [{$name}] is not defined in the application.");
        }

        return $name;
    }
}
