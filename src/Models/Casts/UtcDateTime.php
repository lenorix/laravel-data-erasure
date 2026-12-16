<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Models\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Stores dates as UTC at second precision, whatever the application timezone is.
 *
 * Eloquent's own date casts use the application timezone and store no offset,
 * which would make the database and the journal drift apart.
 *
 * @implements CastsAttributes<CarbonImmutable|null, DateTimeInterface|string|null>
 */
final class UtcDateTime implements CastsAttributes
{
    public const STORAGE_FORMAT = 'Y-m-d H:i:s';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->setMicrosecond(0);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Cannot read [{$key}] as a date.");
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->setMicrosecond(0);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof DateTimeInterface && ! is_string($value)) {
            throw new InvalidArgumentException("Cannot store [{$key}] as a date.");
        }

        return CarbonImmutable::parse($value)->utc()->setMicrosecond(0)->format(self::STORAGE_FORMAT);
    }
}
