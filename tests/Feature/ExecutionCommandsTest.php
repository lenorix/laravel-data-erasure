<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\Execution\StrategyResolver;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Tests\Support\FakeStrategy;

beforeEach(function () {
    FakeStrategy::reset();
    app()->singleton(StrategyResolver::class, fn ($app) => new StrategyResolver($app, ['custom' => FakeStrategy::class]));
});

it('processes pending requests and succeeds', function () {
    $request = ErasureRequest::factory()->create(['effective_at' => now()->subDay()]);

    $this->artisan('erasure:process')->expectsOutputToContain('1 executed')->assertExitCode(0);

    expect($request->fresh()->executed_at)->not->toBeNull();
});

it('exits with an error when a request fails', function () {
    $request = ErasureRequest::factory()->create(['effective_at' => now()->subDay()]);
    FakeStrategy::$failing[$request->id] = true;

    $this->artisan('erasure:process')->assertExitCode(1);
})->group('INV-039');

it('replays executed requests', function () {
    ErasureRequest::factory()->executed()->create(['effective_at' => now()->subDay()]);

    $this->artisan('erasure:replay')->expectsOutputToContain('1 executed')->assertExitCode(0);

    expect(FakeStrategy::$calls)->toHaveCount(1);
});

it('replay accepts a connection and a since date', function () {
    ErasureRequest::factory()->executed(now()->subYear()->toImmutable())->create(['effective_at' => now()->subYears(2), 'connection' => 'testing']);
    ErasureRequest::factory()->executed()->create(['effective_at' => now()->subDay(), 'connection' => 'other']);

    $this->artisan('erasure:replay --connection=testing --since='.now()->subDays(10)->toDateString())->expectsOutputToContain('0 executed')->assertExitCode(0);

    expect(FakeStrategy::$calls)->toBe([]);
});

it('replay rejects an invalid since date', function () {
    $this->artisan('erasure:replay --since=not-a-date')->assertExitCode(1);
})->group('INV-039');
