<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Tests\Support;

use Carbon\CarbonImmutable;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded generator of erasure records for property tests (no dependencies).
 * Put the seed in the assertion message so a failure can be reproduced.
 */
final class RandomRecords
{
    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    private Randomizer $random;

    public function __construct(public readonly int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function ulid(): string
    {
        $ulid = '';
        $ulid .= (string) $this->random->getInt(0, 7);

        for ($i = 0; $i < 25; $i++) {
            $ulid .= self::ALPHABET[$this->random->getInt(0, 31)];
        }

        return $ulid;
    }

    public function date(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($this->random->getInt(1_500_000_000, 2_000_000_000));
    }

    public function nullableDate(): ?CarbonImmutable
    {
        return $this->random->getInt(0, 2) === 0 ? null : $this->date();
    }

    public function record(?string $id = null): ErasureRecord
    {
        $strategy = [ErasureStrategy::Delete, ErasureStrategy::Redact, ErasureStrategy::Custom][$this->random->getInt(0, 2)];

        $payload = match ($strategy) {
            ErasureStrategy::Delete => ['key' => 'id'],
            ErasureStrategy::Redact => ['key' => 'id', 'columns' => ['email' => null, 'name' => 'redacted', 'age' => 0]],
            ErasureStrategy::Custom => $this->random->getInt(0, 1) === 0 ? null : ['reason' => 'x', 'nested' => ['a' => 1, 'b' => [1, 2]]],
        };

        return ErasureRecord::make(
            id: $id ?? $this->ulid(),
            connection: 'testing',
            container: ['users', 'accounts', 'public.profiles'][$this->random->getInt(0, 2)],
            model: $this->random->getInt(0, 1) === 0 ? null : 'App\\Models\\User',
            recordId: (string) $this->random->getInt(1, 1_000_000),
            strategy: $strategy,
            payload: $payload,
            effectiveAt: $this->date(),
            executedAt: $this->nullableDate(),
            createdAt: $this->date(),
            updatedAt: $this->date(),
            deletedAt: $this->nullableDate(),
        );
    }

    /**
     * A different representation of the same request: same identity, random state.
     */
    public function variantOf(ErasureRecord $record): ErasureRecord
    {
        return $record->withState($this->nullableDate(), $this->nullableDate(), $this->date(), $this->date());
    }
}
