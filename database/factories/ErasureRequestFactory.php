<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Database\Factories;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

/**
 * @extends Factory<ErasureRequest>
 */
class ErasureRequestFactory extends Factory
{
    protected $model = ErasureRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);

        return [
            'group_id' => null,
            'connection' => 'testing',
            'container' => 'users',
            'model' => 'user',
            'record_id' => (string) fake()->unique()->numberBetween(1, 1_000_000),
            'strategy' => ErasureStrategy::Custom,
            'payload' => null,
            'effective_at' => $now,
            'executed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];
    }

    public function executed(?CarbonImmutable $at = null): static
    {
        return $this->state(fn (): array => ['executed_at' => $at ?? CarbonImmutable::now('UTC')->setMicrosecond(0)]);
    }

    public function cancelled(?CarbonImmutable $at = null): static
    {
        return $this->state(fn (): array => ['deleted_at' => $at ?? CarbonImmutable::now('UTC')->setMicrosecond(0)]);
    }
}
