<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Events\ErasureRegistered;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Tests\Support\TestUser;

it('registers a request from a table in the journal and the database', function () {
    $result = LaravelDataErasure::table('users')->whereKey(42)->register();

    $request = ErasureRequest::query()->sole();
    $lines = $this->journalLines();

    expect($result->fullyPersisted())->toBeTrue()
        ->and($request->id)->toBe($result->record->id)->toBe(strtolower($request->id))
        ->and($request->connection)->toBe('testing')
        ->and($request->container)->toBe('users')
        ->and($request->record_id)->toBe('42')
        ->and($request->strategy)->toBe(ErasureStrategy::Custom)
        ->and($request->payload)->toBeNull()
        ->and($request->executed_at)->toBeNull()
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['id'])->toBe($request->id);
})->group('INV-001', 'INV-007');

it('takes connection, table, key and morph alias from a model', function () {
    Relation::morphMap(['user' => TestUser::class]);
    $user = TestUser::query()->create(['name' => 'Ana', 'email' => 'ana@example.test']);

    $result = LaravelDataErasure::model($user)->register();

    expect($result->record->connection)->toBe('testing')
        ->and($result->record->container)->toBe('users')
        ->and($result->record->recordId)->toBe((string) $user->getKey())
        ->and($result->record->model)->toBe('user');

    Relation::morphMap([], false);
});

it('stores the model class when there is no morph alias', function () {
    $user = TestUser::query()->create(['name' => 'Ana']);

    expect(LaravelDataErasure::model($user)->register()->record->model)->toBe(TestUser::class);
});

it('uses custom as the default strategy and stores the payloads of the others', function () {
    $custom = LaravelDataErasure::table('users')->whereKey(1)->toRecord();
    $delete = LaravelDataErasure::table('users')->whereKey(1)->delete()->toRecord();
    $redact = LaravelDataErasure::table('users')->whereKey(1, 'uuid')->redact(['email' => null, 'name' => 'x'])->toRecord();

    expect($custom->strategy)->toBe(ErasureStrategy::Custom)->and($custom->payload)->toBeNull()
        ->and($delete->strategy)->toBe(ErasureStrategy::Delete)->and($delete->payload)->toBe(['key' => 'id'])
        ->and($redact->strategy)->toBe(ErasureStrategy::Redact)
        ->and($redact->payload)->toBe(['key' => 'uuid', 'columns' => ['email' => null, 'name' => 'x']]);
});

it('does not erase anything nor persist before register() is called', function () {
    $user = TestUser::query()->create(['name' => 'Ana']);

    LaravelDataErasure::model($user)->delete();
    LaravelDataErasure::model($user)->redact(['name' => null])->toRecord();

    expect(TestUser::query()->count())->toBe(1)->and(ErasureRequest::query()->count())->toBe(0);

    LaravelDataErasure::model($user)->delete()->register();

    expect(TestUser::query()->count())->toBe(1)
        ->and($user->fresh()->name)->toBe('Ana');
});

it('defaults the effective date to now and honours an explicit one', function () {
    $now = LaravelDataErasure::table('users')->whereKey(1)->toRecord();
    $later = LaravelDataErasure::table('users')->whereKey(1)->effectiveAt('2030-01-01 12:00:00')->toRecord();

    expect(abs($now->effectiveAt->diffInSeconds(now())))->toBeLessThan(5)
        ->and($later->effectiveAt->toIso8601ZuluString())->toBe('2030-01-01T12:00:00Z');
});

it('stores the resolved connection explicitly so a later default change does not move it', function () {
    LaravelDataErasure::table('users')->whereKey(1)->register();

    config()->set('database.connections.other', config('database.connections.testing'));
    config()->set('database.default', 'other');

    expect(DB::connection('testing')->table('erasure_requests')->value('connection'))->toBe('testing');
})->group('INV-049', 'INV-059');

it('rejects invalid targets', function (Closure $build) {
    $build();
})->with([
    'unknown connection' => [fn () => LaravelDataErasure::table('users')->connection('nope')->whereKey(1)->toRecord()],
    'missing key' => [fn () => LaravelDataErasure::table('users')->toRecord()],
    'bad container' => [fn () => LaravelDataErasure::table('users; drop')->whereKey(1)->toRecord()],
    'unsaved model' => [fn () => LaravelDataErasure::model(new TestUser)],
    'bad redact column' => [fn () => LaravelDataErasure::table('users')->whereKey(1)->redact(['a b' => null])->toRecord()],
])->throws(InvalidErasureRecordException::class)->group('INV-043');

it('gives every request a new ULID even for the same record', function () {
    $a = LaravelDataErasure::table('users')->whereKey(1)->register();
    $b = LaravelDataErasure::table('users')->whereKey(1)->register();

    expect($a->record->id)->not->toBe($b->record->id)->and(ErasureRequest::query()->count())->toBe(2);
})->group('INV-001', 'INV-024');

it('emits ErasureRegistered on success', function () {
    Event::fake([ErasureRegistered::class]);

    LaravelDataErasure::table('users')->whereKey(1)->register();

    Event::assertDispatched(ErasureRegistered::class, fn ($e) => $e->result->fullyPersisted());
});

it('keeps the request in the journal when the database fails and reports it', function () {
    Event::fake([ErasureRegistered::class, ErasurePersistenceFailed::class]);
    Schema::drop('erasure_requests');

    $result = LaravelDataErasure::table('users')->whereKey(7)->register();

    expect($result->databasePersisted())->toBeFalse()
        ->and($result->journalPersisted())->toBeTrue()
        ->and($result->degraded())->toBeTrue()
        ->and($result->fullyPersisted())->toBeFalse()
        ->and($this->journalLines())->toHaveCount(1);

    Event::assertDispatched(ErasurePersistenceFailed::class);
    Event::assertDispatched(ErasureRegistered::class);
})->group('INV-009', 'INV-014', 'INV-057');

it('keeps the request in the database when the journal fails and reports it', function () {
    Event::fake([ErasureRegistered::class, ErasureJournalFailed::class]);
    mkdir($this->journalDir, 0775, true);
    mkdir($this->journalDir.'/erasure-log.jsonl');

    $result = LaravelDataErasure::table('users')->whereKey(7)->register();

    expect($result->databasePersisted())->toBeTrue()
        ->and($result->journalPersisted())->toBeFalse()
        ->and($result->degraded())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(1);

    Event::assertDispatched(ErasureJournalFailed::class, fn ($e) => str_ends_with($e->destination, 'erasure-log.jsonl'));
})->group('INV-010', 'INV-014', 'INV-057');

it('throws and never reports success when both mechanisms fail', function () {
    Event::fake([ErasureRegistered::class, ErasurePersistenceFailed::class]);
    Schema::drop('erasure_requests');
    mkdir($this->journalDir, 0775, true);
    mkdir($this->journalDir.'/erasure-log.jsonl');

    try {
        LaravelDataErasure::table('users')->whereKey(7)->register();
        $this->fail('Expected PersistenceFailedException');
    } catch (PersistenceFailedException $exception) {
        expect($exception->result->lost())->toBeTrue()->and($exception->result->record->recordId)->toBe('7');
    }

    Event::assertNotDispatched(ErasureRegistered::class);
    Event::assertDispatched(ErasurePersistenceFailed::class);
})->group('INV-015', 'INV-014');

it('registers with the journal disabled', function () {
    config()->set('data-erasure.journal.enabled', false);

    $result = LaravelDataErasure::table('users')->whereKey(1)->register();

    expect($result->fullyPersisted())->toBeTrue()->and($this->journalLines())->toBe([]);
});

it('fails with the journal disabled and the database down', function () {
    config()->set('data-erasure.journal.enabled', false);
    Schema::drop('erasure_requests');

    LaravelDataErasure::table('users')->whereKey(1)->register();
})->throws(PersistenceFailedException::class)->group('INV-015');

it('retries a degraded registration keeping the ULID and without duplicating the row', function () {
    Schema::rename('erasure_requests', 'erasure_requests_off');
    $first = LaravelDataErasure::table('users')->whereKey(9)->register();
    Schema::rename('erasure_requests_off', 'erasure_requests');

    expect($first->databasePersisted())->toBeFalse();

    $retry = LaravelDataErasure::persist($first->record);
    $again = LaravelDataErasure::persist($first->record);

    expect($retry->fullyPersisted())->toBeTrue()
        ->and($again->fullyPersisted())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(1)
        ->and(ErasureRequest::query()->sole()->id)->toBe($first->record->id);
})->group('INV-060');

it('writes the journal before the database', function () {
    $order = [];
    DB::listen(function ($query) use (&$order) {
        if (str_starts_with($query->sql, 'insert')) {
            $order[] = ['db', is_file($this->journalDir.'/erasure-log.jsonl')];
        }
    });

    LaravelDataErasure::table('users')->whereKey(1)->register();

    expect($order)->toBe([['db', true]]);
});

it('refuses to persist a different request under an ULID that already exists', function () {
    $first = LaravelDataErasure::table('users')->whereKey(1)->register();
    $before = lineCount($this->journalDir.'/erasure-log.jsonl');
    $other = ErasureRecord::fromArray(array_merge($first->record->toArray(), ['record_id' => '999']));

    expect(fn () => LaravelDataErasure::persist($other))->toThrow(InvalidErasureRecordException::class)
        ->and(lineCount($this->journalDir.'/erasure-log.jsonl'))->toBe($before)
        ->and(ErasureRequest::withTrashed()->findOrFail($first->record->id)->record_id)->toBe($first->record->recordId);
});

it('refuses to persist a record that already carries an execution or a cancellation', function (string $field) {
    $base = LaravelDataErasure::table('users')->whereKey('7')->custom()->toRecord();
    $now = now()->toImmutable();
    $record = ErasureRecord::make(
        id: $base->id, connection: $base->connection, container: $base->container, model: null, recordId: '7',
        strategy: $base->strategy, payload: null, effectiveAt: $base->effectiveAt,
        executedAt: $field === 'executed' ? $now : null, createdAt: $base->createdAt, updatedAt: $now,
        deletedAt: $field === 'cancelled' ? $now : null,
    );

    expect(fn () => LaravelDataErasure::persist($record))->toThrow(InvalidErasureRecordException::class)
        ->and(ErasureRequest::withTrashed()->count())->toBe(0);
})->with(['executed', 'cancelled']);

it('refuses to persist a new request into a batch that already exists, but retries one of its own', function () {
    $batch = LaravelDataErasure::batch()
        ->add(fn ($e) => $e->table('a')->whereKey('1')->custom())
        ->add(fn ($e) => $e->table('b')->whereKey('1')->custom())
        ->register();
    $own = ErasureRecord::fromModel(ErasureRequest::query()->where('group_id', $batch->id)->firstOrFail());
    $intruder = ErasureRecord::make(
        id: strtolower((string) Str::ulid()), connection: $own->connection, container: 'c', model: null, recordId: '9',
        strategy: $own->strategy, payload: null, effectiveAt: $own->effectiveAt, executedAt: null, createdAt: $own->createdAt,
        updatedAt: $own->updatedAt, deletedAt: null, groupId: $batch->id,
    );

    expect(fn () => LaravelDataErasure::persist($intruder))->toThrow(InvalidErasureRecordException::class)
        ->and(ErasureRequest::query()->where('group_id', $batch->id)->count())->toBe(2)
        ->and(fn () => LaravelDataErasure::persist($own))->not->toThrow(Throwable::class);
});
