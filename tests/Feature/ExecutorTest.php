<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Events\ErasureExecuted;
use Lenorix\LaravelDataErasure\Events\ErasureFailed;
use Lenorix\LaravelDataErasure\Exceptions\InvalidConfigurationException;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Execution\StrategyResolver;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Lenorix\LaravelDataErasure\Tests\Support\FakeStrategy;

beforeEach(function () {
    FakeStrategy::reset();
    app()->singleton(StrategyResolver::class, fn ($app) => new StrategyResolver($app, ['custom' => FakeStrategy::class, 'delete' => FakeStrategy::class, 'redact' => FakeStrategy::class]));
});

function due(array $attributes = []): ErasureRequest
{
    return ErasureRequest::factory()->create(array_merge(['effective_at' => now()->subDay()], $attributes));
}

function executor(): Executor
{
    return app(Executor::class);
}

it('executes due pending requests and records the execution in the database and the journal', function () {
    Event::fake([ErasureExecuted::class]);
    $request = due();

    $summary = executor()->process();

    $row = $request->fresh();

    expect($summary->executed)->toBe(1)
        ->and($summary->hasErrors())->toBeFalse()
        ->and($row->executed_at)->not->toBeNull()
        ->and(FakeStrategy::$calls)->toBe([[$request->id, ErasureExecutionMode::Normal]])
        ->and($this->journalLines())->toHaveCount(1)
        ->and($this->journalLines()[0]['executed_at'])->toBe($row->executed_at->toIso8601ZuluString());

    Event::assertDispatched(ErasureExecuted::class, fn ($e) => $e->mode === ErasureExecutionMode::Normal);
});

it('does not execute before the effective date', function () {
    due(['effective_at' => now()->addDay()]);

    expect(executor()->process()->executed)->toBe(0)->and(FakeStrategy::$calls)->toBe([]);
})->group('INV-025');

it('executes once the effective date is reached', function () {
    $request = due(['effective_at' => now()->addDay()]);

    expect(executor()->process(CarbonImmutable::now('UTC')->addDays(2))->executed)->toBe(1)
        ->and($request->fresh()->executed_at)->not->toBeNull();
})->group('INV-025');

it('does not process completed requests again', function () {
    due();
    executor()->process();

    $again = executor()->process();

    expect($again->examined)->toBe(0)->and(FakeStrategy::$calls)->toHaveCount(1);
})->group('INV-029');

it('never executes cancelled requests, in normal or replay mode', function () {
    $request = due();
    LaravelDataErasure::cancel($request->id);

    expect(executor()->process()->executed)->toBe(0)
        ->and(executor()->replay()->executed)->toBe(0)
        ->and(FakeStrategy::$calls)->toBe([]);
})->group('INV-018', 'INV-034');

it('keeps a failing request pending, reports it and lets it be retried', function () {
    Event::fake([ErasureFailed::class, ErasureExecuted::class]);
    $request = due();
    FakeStrategy::$failing[$request->id] = true;

    $summary = executor()->process();

    expect($summary->failed)->toBe(1)
        ->and($summary->hasErrors())->toBeTrue()
        ->and($request->fresh()->executed_at)->toBeNull()
        ->and($this->journalLines())->toBe([]);

    Event::assertDispatched(ErasureFailed::class, fn ($e) => $e->reason === 'strategy failed');
    Event::assertNotDispatched(ErasureExecuted::class);

    FakeStrategy::$failing = [];

    expect(executor()->process()->executed)->toBe(1)->and($request->fresh()->executed_at)->not->toBeNull();
})->group('INV-027', 'INV-031');

it('one failure does not stop the rest of the batch', function () {
    $bad = due();
    $good = due();
    FakeStrategy::$failing[$bad->id] = true;

    $summary = executor()->process();

    expect($summary->failed)->toBe(1)->and($summary->executed)->toBe(1)->and($good->fresh()->executed_at)->not->toBeNull();
});

it('replay reapplies executed requests and tells the strategy it is a replay', function () {
    $request = due(['executed_at' => now()->subHours(2)]);

    $summary = executor()->replay();

    expect($summary->executed)->toBe(1)
        ->and(FakeStrategy::$calls)->toBe([[$request->id, ErasureExecutionMode::Replay]])
        ->and($request->fresh()->executed_at->greaterThan(now()->subHour()))->toBeTrue();
})->group('INV-032', 'INV-033', 'INV-040', 'INV-064');

it('replay respects the effective date', function () {
    due(['effective_at' => now()->addDay(), 'executed_at' => now()->subDay()]);

    expect(executor()->replay()->executed)->toBe(0);
})->group('INV-035');

it('replay can be limited to a connection', function () {
    $mysql = due(['connection' => 'mysql', 'executed_at' => now()->subDay()]);
    $other = due(['connection' => 'testing', 'executed_at' => now()->subDay()]);

    executor()->replay('mysql');

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$mysql->id]);
});

it('replay with since only takes pending requests or those executed at or after the date', function () {
    $old = due(['executed_at' => '2026-01-01 00:00:00']);
    $recent = due(['executed_at' => '2026-12-02 00:00:00']);
    $pending = due();

    executor()->replay(null, CarbonImmutable::parse('2026-12-01', 'UTC'));

    expect(array_column(FakeStrategy::$calls, 0))->toContain($recent->id, $pending->id)->not->toContain($old->id);
});

it('executes a due request once and leaves a future one alone', function () {
    $request = due();
    due(['effective_at' => now()->addDay()]);

    expect(executor()->process()->executed)->toBe(1)
        ->and(executor()->process()->executed)->toBe(0)
        ->and(FakeStrategy::$calls)->toHaveCount(1)
        ->and(FakeStrategy::$calls[0][0])->toBe($request->id);
});

it('does not apply a request that was cancelled while it waited for its turn', function () {
    $first = due();
    $second = due();

    // The second is already selected when the first one runs and cancels it:
    // the check under the lock sees the cancellation.
    FakeStrategy::$onExecute = fn () => LaravelDataErasure::cancel($second->id);

    $summary = executor()->process();

    expect($summary->executed)->toBe(1)->and($summary->skipped)->toBe(1)
        ->and(array_column(FakeStrategy::$calls, 0))->toBe([$first->id]);
})->group('INV-023');

it('skips a request another process is working on', function () {
    app()->singleton(RequestLock::class, fn ($app) => new RequestLock($app->make('cache'), 0));
    $request = due();
    $held = Cache::getStore()->lock('laravel-data-erasure:request:'.$request->id, 30);
    $held->get();

    try {
        $summary = executor()->process();
    } finally {
        $held->release();
    }

    expect($summary->locked)->toBe(1)->and($summary->executed)->toBe(0)->and(FakeStrategy::$calls)->toBe([]);
})->group('INV-030');

it('does not count an execution as done when it could not be recorded anywhere', function () {
    config()->set('data-erasure.journal.enabled', false);
    $request = due();
    ErasureRequest::saving(fn () => throw new RuntimeException('db write failed'));

    $summary = executor()->process();

    expect($summary->failed)->toBe(1)->and($summary->executed)->toBe(0)->and($request->fresh()->executed_at)->toBeNull();
})->group('INV-015', 'INV-027');

it('still counts the execution when only the journal could not record it', function () {
    $request = due();
    mkdir($this->journalDir, 0775, true);
    mkdir($this->journalDir.'/erasure-log.jsonl');

    $summary = executor()->process();

    expect($summary->executed)->toBe(1)->and($request->fresh()->executed_at)->not->toBeNull();
});

it('a strategy that cannot be resolved leaves the request pending', function () {
    app()->singleton(StrategyResolver::class, fn ($app) => new StrategyResolver($app, []));
    $request = due();

    $summary = executor()->process();

    expect($summary->failed)->toBe(1)->and($request->fresh()->executed_at)->toBeNull();
})->group('INV-067');

it('records an execution next to a cancellation that slipped in while the strategy ran, and says so', function () {
    $request = due();
    FakeStrategy::$onExecute = function () use ($request) {
        // The lock expired while the strategy was running and a cancellation got in.
        Cache::getStore()->lock('laravel-data-erasure:request:'.$request->id, 1)->forceRelease();
        LaravelDataErasure::cancel($request->id);
    };

    $summary = executor()->process();
    $row = ErasureRequest::withTrashed()->findOrFail($request->id);

    expect($summary->executed)->toBe(1)->and($summary->warnings)->toHaveCount(1)
        ->and($row->executed_at)->not->toBeNull()->and($row->deleted_at)->not->toBeNull();

    $last = array_values(array_filter($this->journalLines(), fn ($l) => $l['id'] === $request->id));

    expect(end($last)['executed_at'])->not->toBeNull()->and(end($last)['deleted_at'])->not->toBeNull();
});

it('holds the lock of a request for the configured number of seconds', function () {
    config()->set('data-erasure.execution.lock_seconds', 600);

    expect(app(ErasureConfig::class)->executionLockSeconds())->toBe(600);

    config()->set('data-erasure.execution.lock_seconds', 5);

    expect(fn () => app(ErasureConfig::class)->executionLockSeconds())
        ->toThrow(InvalidConfigurationException::class);
});
