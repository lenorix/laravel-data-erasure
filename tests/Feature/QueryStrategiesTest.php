<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\Exceptions\UnsupportedStrategyException;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Execution\Strategies\DeleteStrategy;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;

function seedUsers(): void
{
    DB::table('users')->insert([
        ['id' => 1, 'name' => 'Ana', 'email' => 'ana@example.test'],
        ['id' => 2, 'name' => 'Luis', 'email' => 'luis@example.test'],
    ]);
}

it('physically deletes only the registered row through the Query Builder', function () {
    seedUsers();
    LaravelDataErasure::table('users')->whereKey(1)->delete()->register();

    $summary = app(Executor::class)->process();

    expect($summary->executed)->toBe(1)
        ->and(DB::table('users')->pluck('id')->all())->toBe([2]);
})->group('INV-063');

it('does not turn a physical delete into a soft delete', function () {
    Schema::table('users', fn (Blueprint $table) => $table->softDeletes());
    seedUsers();
    LaravelDataErasure::table('users')->whereKey(1)->delete()->register();

    app(Executor::class)->process();

    expect(DB::table('users')->where('id', 1)->exists())->toBeFalse();
})->group('INV-063');

it('redacts the registered columns without touching the others', function () {
    seedUsers();
    LaravelDataErasure::table('users')->whereKey(1)->redact(['email' => null, 'name' => 'redacted'])->register();

    app(Executor::class)->process();

    expect((array) DB::table('users')->find(1))->toBe(['id' => 1, 'name' => 'redacted', 'email' => null])
        ->and(DB::table('users')->find(2)->name)->toBe('Luis');
});

it('is idempotent: repeating them or a missing row is a success, also in replay', function () {
    seedUsers();
    LaravelDataErasure::table('users')->whereKey(1)->delete()->register();
    LaravelDataErasure::table('users')->whereKey(2)->redact(['email' => null])->register();
    LaravelDataErasure::table('users')->whereKey(999)->delete()->register();

    $first = app(Executor::class)->process();
    $replay = app(Executor::class)->replay();

    expect($first->executed)->toBe(3)->and($replay->executed)->toBe(3)->and($replay->failed)->toBe(0);
})->group('INV-033');

it('re-erases data that a restored backup brought back', function () {
    seedUsers();
    LaravelDataErasure::table('users')->whereKey(1)->delete()->register();
    app(Executor::class)->process();

    DB::table('users')->insert(['id' => 1, 'name' => 'Ana', 'email' => 'ana@example.test']); // "restore"

    app(Executor::class)->replay();

    expect(DB::table('users')->where('id', 1)->exists())->toBeFalse();
})->group('INV-040');

it('works with a key column other than id and with string keys', function () {
    Schema::create('contacts', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('email')->nullable();
    });
    DB::table('contacts')->insert([['uuid' => 'abc-1', 'email' => 'a@x.test'], ['uuid' => 'abc-2', 'email' => 'b@x.test']]);
    LaravelDataErasure::table('contacts')->whereKey('abc-1', 'uuid')->delete()->register();

    app(Executor::class)->process();

    expect(DB::table('contacts')->pluck('uuid')->all())->toBe(['abc-2']);
});

it('binds values so a hostile record id cannot inject SQL', function () {
    seedUsers();
    LaravelDataErasure::table('users')->whereKey("1' OR '1'='1")->delete()->register();

    app(Executor::class)->process();

    expect(DB::table('users')->count())->toBe(2);
})->group('INV-043', 'INV-058');

it('a failing query keeps the request pending', function () {
    LaravelDataErasure::table('missing_table')->whereKey(1)->delete()->register();

    $summary = app(Executor::class)->process();

    expect($summary->failed)->toBe(1);
})->group('INV-031');

it('does not consider executed a strategy that the engine does not support', function () {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mongodb');
    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->andReturn($connection);

    $record = LaravelDataErasure::table('contacts')->whereKey(1)->delete()->toRecord();

    expect(fn () => (new DeleteStrategy($manager))->execute($record, ErasureExecutionMode::Normal))
        ->toThrow(UnsupportedStrategyException::class);
})->group('INV-067');

it('leaves an unsupported request pending when run by the executor', function () {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mongodb');
    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->andReturn($connection);
    app()->bind(DeleteStrategy::class, fn () => new DeleteStrategy($manager));
    LaravelDataErasure::table('contacts')->whereKey(1)->delete()->register();

    $summary = app(Executor::class)->process();

    expect($summary->failed)->toBe(1)->and($summary->executed)->toBe(0);
})->group('INV-067');

it('erases data of a connection chosen by the request, not the default one', function () {
    config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    Schema::connection('second')->create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
    });
    DB::connection('second')->table('users')->insert(['id' => 1, 'name' => 'Ana']);
    seedUsers();
    LaravelDataErasure::table('users')->connection('second')->whereKey(1)->delete()->register();

    app(Executor::class)->process();

    expect(DB::connection('second')->table('users')->count())->toBe(0)->and(DB::table('users')->count())->toBe(2);
})->group('INV-049', 'INV-059');
