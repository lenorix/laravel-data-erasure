<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lenorix\LaravelDataErasure\Database\Factories\ErasureRequestFactory;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Models\Casts\UtcDateTime;

/**
 * An erasure request: which record must be erased, how and from when.
 *
 * @property string $id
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

    /** @var list<string> */
    protected $guarded = [];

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
