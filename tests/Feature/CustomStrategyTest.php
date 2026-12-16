<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\Events\ErasureFailed;
use Lenorix\LaravelDataErasure\Events\ErasureRequested;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Tests\Support\TestUser;

function customRequest(): ErasureRequest
{
    return ErasureRequest::factory()->create(['effective_at' => now()->subDay(), 'container' => 'users', 'model' => TestUser::class]);
}

it('executes when a listener confirms', function () {
    $request = customRequest();
    $seen = null;
    Event::listen(ErasureRequested::class, function (ErasureRequested $e) use (&$seen) {
        $seen = $e;
        $e->confirm();
    });

    $summary = app(Executor::class)->process();

    expect($summary->executed)->toBe(1)
        ->and($request->fresh()->executed_at)->not->toBeNull()
        ->and($seen->record->id)->toBe($request->id)
        ->and($seen->mode)->toBe(ErasureExecutionMode::Normal)
        ->and($seen->isModel(TestUser::class))->toBeTrue();
})->group('INV-026', 'INV-028', 'INV-046');

it('stays pending and reports the reason when nobody confirms', function () {
    Event::fake([ErasureFailed::class]);
    $request = customRequest();
    Event::listen(ErasureRequested::class, function () {});

    $summary = app(Executor::class)->process();

    expect($summary->failed)->toBe(1)->and($request->fresh()->executed_at)->toBeNull();
    Event::assertDispatched(ErasureFailed::class, fn ($e) => str_contains($e->reason, 'No listener confirmed'));
})->group('INV-026', 'INV-027');

it('stays pending when there are no listeners at all', function () {
    $request = customRequest();

    expect(app(Executor::class)->process()->failed)->toBe(1)->and($request->fresh()->executed_at)->toBeNull();
})->group('INV-026');

it('stays pending when a listener throws even if another confirmed', function () {
    $request = customRequest();
    Event::listen(ErasureRequested::class, fn (ErasureRequested $e) => $e->confirm());
    Event::listen(ErasureRequested::class, fn () => throw new RuntimeException('search index down'));

    $summary = app(Executor::class)->process();

    expect($summary->failed)->toBe(1)
        ->and($summary->failures[0])->toContain('search index down')
        ->and($request->fresh()->executed_at)->toBeNull();
})->group('INV-026', 'INV-031');

it('is executed when several listeners run, one handling it and the others not', function () {
    $request = customRequest();
    Event::listen(ErasureRequested::class, function (ErasureRequested $e) {
        if (! $e->isModel(Model::class)) {
            return;
        }
    });
    Event::listen(ErasureRequested::class, fn (ErasureRequested $e) => $e->confirm());

    expect(app(Executor::class)->process()->executed)->toBe(1);
})->group('INV-026');

it('lets the application tell replay from normal execution', function () {
    $request = ErasureRequest::factory()->executed()->create(['effective_at' => now()->subDay()]);
    $modes = [];
    Event::listen(ErasureRequested::class, function (ErasureRequested $e) use (&$modes) {
        $modes[] = [$e->mode, $e->isReplay()];
        $e->confirm();
    });

    app(Executor::class)->replay();

    expect($modes)->toBe([[ErasureExecutionMode::Replay, true]]);
})->group('INV-064');

it('runs a registered request end to end with its own date', function () {
    Event::listen(ErasureRequested::class, fn (ErasureRequested $e) => $e->confirm());
    $user = TestUser::query()->create(['name' => 'Ana']);

    LaravelDataErasure::model($user)->register();

    expect(app(Executor::class)->process()->executed)->toBe(1)
        ->and(TestUser::query()->count())->toBe(1);
});
