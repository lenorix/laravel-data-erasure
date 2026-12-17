<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lenorix\LaravelDataErasure\Database\Factories\ErasureRequestFactory;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Exceptions\CannotRestoreCancelledRequest;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\ImmutableFieldException;
use Lenorix\LaravelDataErasure\Models\Casts\UtcDateTime;
use Lenorix\LaravelDataErasure\Registration\Canceller;

/**
 * An erasure request: which record must be erased, how and from when.
 *
 * @property string $id
 * @property string|null $group_id
 * @property string $connection
 * @property string $container
 * @property string|null $model
 * @property string $record_id
 * @property ErasureStrategy $strategy
 * @property array<string, mixed>|null $payload
 * @property CarbonImmutable $effective_at
 * @property CarbonImmutable|null $executed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
class ErasureRequest extends Model
{
    /** @use HasFactory<ErasureRequestFactory> */
    use HasFactory;

    use HasUlids;
    use SoftDeletes;

    /**
     * Dates come from the ErasureRecord, never from Eloquent, so the database
     * and the journal always carry exactly the same values.
     */
    public $timestamps = false;

    /**
     * Fields that define the request. They never change once registered.
     *
     * @var list<string>
     */
    public const IMMUTABLE_FIELDS = [
        'id',
        'group_id',
        'connection',
        'container',
        'model',
        'record_id',
        'strategy',
        'payload',
        'effective_at',
    ];

    /** @var list<string> */
    protected $guarded = [];

    private static int $packageOperations = 0;

    /**
     * Runs a callback as an internal operation of the package (import, prune,
     * cancellation). Only internal operations may physically remove requests
     * or set state fields in ways the public API forbids.
     *
     * It is public only because the package's own services live in other classes.
     * It is not a security boundary: application code must not call it, since
     * what it allows skips the journal. Like direct database access, that is a
     * documented limit of the package.
     *
     * @internal
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withinPackageOperation(callable $callback): mixed
    {
        self::$packageOperations++;

        try {
            return $callback();
        } finally {
            self::$packageOperations--;
        }
    }

    public static function inPackageOperation(): bool
    {
        return self::$packageOperations > 0;
    }

    protected static function booted(): void
    {
        static::saving(function (self $request): void {
            $request->guardLifecycle();
        });

        static::creating(function (self $request): void {
            $request->guardBatchMembership();
        });
    }

    /**
     * Cancels the request if it has not been executed yet.
     *
     * Physical removal goes through forceDelete(), reserved for the retention policy.
     */
    public function delete()
    {
        if ($this->isForceDeleting()) {
            if (! self::inPackageOperation()) {
                throw ForbiddenOperationException::make('Force delete', 'Only the retention policy (erasure:prune) may remove requests physically.');
            }

            return parent::delete();
        }

        if (! $this->exists) {
            return false;
        }

        try {
            $record = app(Canceller::class)->cancel($this->id)->record;
        } catch (\Throwable $exception) {
            // A listener may throw after the cancellation stands: keep this model truthful.
            $fresh = self::withTrashed()->find($this->id);

            if ($fresh !== null && $fresh->deleted_at !== null) {
                $this->forceFill(['deleted_at' => $fresh->deleted_at, 'updated_at' => $fresh->updated_at])->syncOriginal();
            }

            throw $exception;
        }

        $this->forceFill([
            'deleted_at' => $record->deletedAt,
            'updated_at' => $record->updatedAt,
        ])->syncOriginal();

        return true;
    }

    /**
     * A cancelled request can never be reactivated.
     */
    public function restore(): never
    {
        throw CannotRestoreCancelledRequest::make();
    }

    /**
     * Records the cancellation with explicit dates, as the journal does.
     *
     * @internal
     */
    public function cancelAt(CarbonImmutable $at): void
    {
        self::withinPackageOperation(function () use ($at): void {
            $this->forceFill(['deleted_at' => $at, 'updated_at' => $at])->save();
        });
    }

    protected function performUpdate(Builder $query)
    {
        // Also covers saveQuietly() and withoutEvents(), which skip the saving event.
        $this->guardLifecycle();

        if ($query instanceof ErasureRequestBuilder) {
            $query->allowModelSave();
        }

        return parent::performUpdate($query);
    }

    public function newEloquentBuilder($query): ErasureRequestBuilder
    {
        return new ErasureRequestBuilder($query);
    }

    /**
     * A batch is closed once registered: no request can be added to it afterwards.
     */
    private function guardBatchMembership(): void
    {
        if ($this->group_id === null || self::inPackageOperation()) {
            return;
        }

        if (static::withTrashed()->where('group_id', $this->group_id)->exists()) {
            throw ForbiddenOperationException::make('Adding a request to an existing batch', 'Register a new batch instead.');
        }
    }

    private function guardLifecycle(): void
    {
        if (! $this->exists || self::inPackageOperation()) {
            return;
        }

        foreach (self::IMMUTABLE_FIELDS as $field) {
            if ($this->isDirty($field)) {
                throw ImmutableFieldException::forField($field);
            }
        }

        if ($this->isDirty('deleted_at')) {
            if ($this->getOriginal('deleted_at') !== null) {
                throw CannotRestoreCancelledRequest::make();
            }

            throw ForbiddenOperationException::make('Setting deleted_at', 'Cancel with delete() or LaravelDataErasure::cancel() so the cancellation reaches the journal.');
        }

        if ($this->isDirty('executed_at')) {
            throw ForbiddenOperationException::make('Setting executed_at', 'Only the executor and the importer record executions.');
        }
    }

    public function getTable(): string
    {
        return app(ErasureConfig::class)->tableName();
    }

    public function getConnectionName(): ?string
    {
        return app(ErasureConfig::class)->connectionName();
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'strategy' => ErasureStrategy::class,
            'payload' => 'array',
            'effective_at' => UtcDateTime::class,
            'executed_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'deleted_at' => UtcDateTime::class,
        ];
    }

    protected static function newFactory(): ErasureRequestFactory
    {
        return ErasureRequestFactory::new();
    }
}
