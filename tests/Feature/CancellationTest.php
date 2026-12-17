<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Lenorix\LaravelDataErasure\Events\ErasureCancelled;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelExecutedRequest;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;
use Lenorix\LaravelDataErasure\Exceptions\RequestNotFoundException;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Support\RequestLock;

function registerRequest(): string
{
    return LaravelDataErasure::table('users')->whereKey(1)->register()->record->id;
}

it('cancels with SoftDeletes, keeps the row and writes the cancellation to the journal', function () {
    Event::fake([ErasureCancelled::class]);
    $id = registerRequest();

    $result = LaravelDataErasure::cancel($id);

    $row = ErasureRequest::withTrashed()->findOrFail($id);
    $lines = $this->journalLines();

    expect($result->fullyPersisted())->toBeTrue()
        ->and($row->trashed())->toBeTrue()
        ->and($row->executed_at)->toBeNull()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and($lines)->toHaveCount(2)
        ->and($lines[1]['id'])->toBe($id)
        ->and($lines[1]['deleted_at'])->toBe($row->deleted_at->toIso8601ZuluString())
        ->and($lines[1]['created_at'])->toBe($lines[0]['created_at'])
        ->and($lines[1]['executed_at'])->toBeNull();

    Event::assertDispatched(ErasureCancelled::class, fn ($e) => $e->record->id === $id);
})->group('INV-021', 'INV-022', 'INV-018');

it('journals the cancellation when it is done with delete() on the model', function () {
    $id = registerRequest();

    ErasureRequest::query()->findOrFail($id)->delete();

    expect($this->journalLines())->toHaveCount(2)
        ->and($this->journalLines()[1]['deleted_at'])->not->toBeNull();
})->group('INV-022');

it('updates the in-memory model after cancelling it', function () {
    $request = ErasureRequest::query()->findOrFail(registerRequest());

    $request->delete();

    expect($request->trashed())->toBeTrue()->and($request->isDirty())->toBeFalse();
});

it('is idempotent: cancelling again changes and journals nothing', function () {
    $id = registerRequest();
    LaravelDataErasure::cancel($id);
    $deletedAt = ErasureRequest::withTrashed()->find($id)->deleted_at;

    $again = LaravelDataErasure::cancel($id);

    expect($again->fullyPersisted())->toBeTrue()
        ->and($this->journalLines())->toHaveCount(2)
        ->and(ErasureRequest::withTrashed()->find($id)->deleted_at->equalTo($deletedAt))->toBeTrue();
})->group('INV-021');

it('refuses to cancel an executed request and writes nothing', function () {
    $id = registerRequest();
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->whereKey($id)->update(['executed_at' => now()]));

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(CannotCancelExecutedRequest::class)
        ->and($this->journalLines())->toHaveCount(1)
        ->and(ErasureRequest::query()->find($id))->not->toBeNull();
})->group('INV-020');

it('reports an unknown request', function () {
    LaravelDataErasure::cancel('01j9zk3m4n5p6q7r8s9t0v1w2x');
})->throws(RequestNotFoundException::class);

it('accepts the id in uppercase', function () {
    $id = registerRequest();

    LaravelDataErasure::cancel(strtoupper($id));

    expect(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue();
});

it('writes nothing, anywhere, when the database fails: a cancellation never exists only in the journal', function () {
    Event::fake([ErasureCancelled::class]);
    $id = registerRequest();
    $before = $this->journalLines();

    $fail = true;
    ErasureRequest::saving(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('db write failed');
        }
    });

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(RuntimeException::class)
        ->and($this->journalLines())->toBe($before)
        ->and(ErasureRequest::query()->find($id))->not->toBeNull();

    Event::assertNotDispatched(ErasureCancelled::class);

    $fail = false;

    $retry = LaravelDataErasure::cancel($id);

    expect($retry->fullyPersisted())->toBeTrue()
        ->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue()
        ->and($retry->record->id)->toBe($id)
        ->and($this->journalLines())->toHaveCount(count($before) + 1);
})->group('INV-009', 'INV-014', 'INV-053', 'INV-060');

it('keeps the cancellation in the database when the journal fails', function () {
    Event::fake([ErasureJournalFailed::class]);
    $id = registerRequest();
    unlink($this->journalDir.'/erasure-log.jsonl');
    mkdir($this->journalDir.'/erasure-log.jsonl');

    $result = LaravelDataErasure::cancel($id);

    expect($result->databasePersisted())->toBeTrue()
        ->and($result->journalPersisted())->toBeFalse()
        ->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue();

    Event::assertDispatched(ErasureJournalFailed::class);
})->group('INV-010', 'INV-057');

it('throws and writes nothing when the journal is down and the database fails too', function () {
    $id = registerRequest();
    unlink($this->journalDir.'/erasure-log.jsonl');
    mkdir($this->journalDir.'/erasure-log.jsonl');
    ErasureRequest::saving(fn () => throw new RuntimeException('db write failed'));

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(RuntimeException::class);

    expect(ErasureRequest::query()->find($id))->not->toBeNull();
})->group('INV-015');

it('does not start while another process holds the lock of the request', function () {
    app()->singleton(RequestLock::class, fn ($app) => new RequestLock($app->make('cache'), 0));
    $id = registerRequest();

    $held = Cache::getStore()->lock('laravel-data-erasure:request:'.$id, 30);
    expect($held->get())->toBeTrue();

    try {
        expect(fn () => LaravelDataErasure::cancel($id))->toThrow(ConcurrencyException::class)
            ->and(ErasureRequest::query()->find($id))->not->toBeNull();
    } finally {
        $held->release();
    }

    expect(LaravelDataErasure::cancel($id)->fullyPersisted())->toBeTrue();
})->group('INV-023');

it('does not fail when the table is missing before looking the request up', function () {
    Schema::drop('erasure_requests');

    LaravelDataErasure::cancel('01j9zk3m4n5p6q7r8s9t0v1w2x');
})->throws(QueryException::class);

it('tells listeners about a cancellation only when the transaction of the application commits', function () {
    $id = registerRequest();
    $seen = [];
    Event::listen(ErasureCancelled::class, function ($e) use (&$seen) {
        $seen[] = $e->record->id;
    });

    DB::beginTransaction();
    LaravelDataErasure::cancel($id);

    expect($seen)->toBe([]);

    DB::rollBack();

    expect($seen)->toBe([])->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeFalse();

    DB::beginTransaction();
    LaravelDataErasure::cancel($id);
    DB::commit();

    expect($seen)->toBe([$id])->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue();
});

it('still announces the cancellation when a listener of another event throws', function () {
    $id = registerRequest();
    unlink($this->journalDir.'/erasure-log.jsonl');
    mkdir($this->journalDir.'/erasure-log.jsonl');
    $cancelled = 0;
    Event::listen(ErasureJournalFailed::class, fn () => throw new RuntimeException('listener'));
    Event::listen(ErasureCancelled::class, function () use (&$cancelled) {
        $cancelled++;
    });

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(RuntimeException::class);

    expect($cancelled)->toBe(1)->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue();
});

it('keeps the model truthful when a listener throws after the cancellation stands', function () {
    $id = registerRequest();
    $model = ErasureRequest::query()->findOrFail($id);
    Event::listen(ErasureCancelled::class, fn () => throw new RuntimeException('listener'));

    expect(fn () => $model->delete())->toThrow(RuntimeException::class);

    expect($model->trashed())->toBeTrue()->and(ErasureRequest::withTrashed()->find($id)->trashed())->toBeTrue();
});
