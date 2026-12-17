<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;
use Lenorix\LaravelDataErasure\LaravelDataErasure;

/**
 * Fluent description of one erasure made of several operations.
 *
 * Every operation is an independent request; the batch only relates them by a
 * shared group id and one effective date. Operations run in the order they
 * were added. Nothing is persisted until register() is called.
 *
 * Nothing in a batch may be personal data: only opaque identifiers.
 */
final class BatchBuilder
{
    /** @var list<ErasureBuilder> */
    private array $operations = [];

    private ?CarbonImmutable $effectiveAt = null;

    private bool $registered = false;

    public function __construct(
        private readonly LaravelDataErasure $erasure,
        private readonly Registrar $registrar,
        private readonly ErasureConfig $config,
    ) {}

    /**
     * One effective date for every operation of the batch. Without it, the
     * batch becomes effective after `defaults.effective_delay_days` (7), which
     * is the window to cancel it.
     */
    public function effectiveAt(DateTimeInterface|string $date): self
    {
        $this->effectiveAt = CarbonImmutable::parse($date)->utc()->setMicrosecond(0);

        return $this;
    }

    /**
     * Adds an operation: a closure that receives a BatchScope and returns the
     * operation, or an operation already built.
     *
     * @param  Closure(BatchScope): ErasureBuilder|ErasureBuilder  $operation
     */
    public function add(Closure|ErasureBuilder $operation): self
    {
        if ($operation instanceof Closure) {
            $operation = $operation(new BatchScope($this->erasure));
        }

        if (! $operation instanceof ErasureBuilder) {
            throw InvalidErasureRecordException::because('A batch operation must be an erasure builder.');
        }

        $this->operations[] = $operation->markAsBatched();

        return $this;
    }

    /**
     * @throws InvalidErasureRecordException
     * @throws PersistenceFailedException
     */
    public function register(): BatchResult
    {
        if ($this->registered) {
            throw InvalidErasureRecordException::because('This batch was already registered: start another one with LaravelDataErasure::batch().');
        }

        if ($this->operations === []) {
            throw InvalidErasureRecordException::because('A batch needs at least one operation.');
        }

        $groupId = strtolower((string) Str::ulid());
        $effectiveAt = $this->effectiveAt ?? CarbonImmutable::now('UTC')->setMicrosecond(0)->addDays($this->config->defaultEffectiveDelayDays());

        $records = [];

        foreach ($this->operations as $operation) {
            $records[] = $operation->toBatchRecord($groupId, $effectiveAt);
        }

        $result = $this->registrar->registerBatch($groupId, $records);
        $this->registered = true;

        return $result;
    }
}
