<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelExecutedRequest;
use Lenorix\LaravelDataErasure\Exceptions\CannotRestoreCancelledRequest;
use Lenorix\LaravelDataErasure\Exceptions\ErasureException;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\ImmutableFieldException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

it('cancels a pending request with delete() and keeps the row', function () {
    $request = ErasureRequest::factory()->create();

    expect($request->delete())->toBeTrue()
        ->and($request->trashed())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and(ErasureRequest::withTrashed()->count())->toBe(1);

    $row = DB::table('erasure_requests')->first();

    expect($row->deleted_at)->not->toBeNull()
        ->and($row->updated_at)->toBe($row->deleted_at);
})->group('INV-021', 'INV-095');

it('cancels with explicit UTC dates whatever the application timezone is', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Asia/Tokyo');

    try {
        $request = ErasureRequest::factory()->create();
        CarbonImmutable::setTestNow('2026-12-20 09:00:00');
        $request->delete();

        $row = DB::table('erasure_requests')->first();
        expect($row->deleted_at)->toBe('2026-12-20 00:00:00');
    } finally {
        CarbonImmutable::setTestNow();
        date_default_timezone_set($previous);
    }
});

it('treats cancelling a cancelled request as a no-op', function () {
    $request = ErasureRequest::factory()->cancelled()->create();
    $deletedAt = DB::table('erasure_requests')->value('deleted_at');

    expect($request->delete())->toBeTrue()
        ->and(DB::table('erasure_requests')->value('deleted_at'))->toBe($deletedAt);
})->group('INV-021');

it('does not allow cancelling an executed request', function () {
    $request = ErasureRequest::factory()->executed()->create();

    $request->delete();
})->throws(CannotCancelExecutedRequest::class)->group('INV-020');

it('never restores a cancelled request', function () {
    $request = ErasureRequest::factory()->cancelled()->create();

    expect(fn () => $request->restore())->toThrow(CannotRestoreCancelledRequest::class)
        ->and(fn () => ErasureRequest::withTrashed()->whereKey($request->id)->restore())->toThrow(CannotRestoreCancelledRequest::class)
        ->and(fn () => ErasureRequest::withTrashed()->whereKey($request->id)->update(['deleted_at' => null]))->toThrow(CannotRestoreCancelledRequest::class)
        ->and(ErasureRequest::withTrashed()->find($request->id)->trashed())->toBeTrue();
})->group('INV-051', 'INV-019');

it('does not reactivate a cancelled request by editing the attribute', function () {
    $request = ErasureRequest::factory()->cancelled()->create();
    $request->deleted_at = null;

    $request->save();
})->throws(CannotRestoreCancelledRequest::class)->group('INV-051');

it('protects every immutable field', function (string $field, mixed $value) {
    $request = ErasureRequest::factory()->create(['payload' => ['key' => 'id']]);

    $request->{$field} = $value;

    $request->save();
})->with([
    'connection' => ['connection', 'other'],
    'container' => ['container', 'accounts'],
    'model' => ['model', 'account'],
    'record_id' => ['record_id', '99999999'],
    'strategy' => ['strategy', 'delete'],
    'payload' => ['payload', ['key' => 'uuid']],
    'effective_at' => ['effective_at', '2030-01-01 00:00:00'],
])->throws(ImmutableFieldException::class)->group('INV-050');

it('protects immutable fields against mass updates', function () {
    $request = ErasureRequest::factory()->create();

    ErasureRequest::query()->whereKey($request->id)->update(['record_id' => 'x']);
})->throws(ImmutableFieldException::class)->group('INV-050');

it('lets only informative fields change on the model', function () {
    $request = ErasureRequest::factory()->create();
    $at = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');

    $request->update(['updated_at' => $at]);

    expect($request->fresh()->updated_at->equalTo($at))->toBeTrue();
});

it('forbids mass delete', function () {
    ErasureRequest::factory()->create();

    ErasureRequest::query()->delete();
})->throws(ForbiddenOperationException::class)->group('INV-085');

it('forbids force delete outside package operations', function () {
    $request = ErasureRequest::factory()->create();

    expect(fn () => $request->forceDelete())->toThrow(ForbiddenOperationException::class)
        ->and(fn () => ErasureRequest::query()->forceDelete())->toThrow(ForbiddenOperationException::class)
        ->and(ErasureRequest::query()->count())->toBe(1);
})->group('INV-048', 'INV-085');

it('allows force delete inside a package operation', function () {
    $request = ErasureRequest::factory()->create();

    ErasureRequest::withinPackageOperation(fn () => $request->forceDelete());

    expect(ErasureRequest::withTrashed()->count())->toBe(0)
        ->and(ErasureRequest::inPackageOperation())->toBeFalse();
})->group('INV-095');

it('leaves package operation mode even when the callback throws', function () {
    try {
        ErasureRequest::withinPackageOperation(fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(ErasureRequest::inPackageOperation())->toBeFalse();
});

it('blocks every mass update outside package operations, including expressions and JSON paths', function (array $values) {
    $values = array_map(fn ($v) => $v === 'RAW_NULL' ? DB::raw('NULL') : $v, $values);
    $request = ErasureRequest::factory()->cancelled()->create(['payload' => ['key' => 'id']]);

    ErasureRequest::withTrashed()->whereKey($request->id)->update($values);
})->with([
    'raw null' => [['deleted_at' => 'RAW_NULL']],
    'json path' => [['payload->key' => 'x']],
    'executed' => [['executed_at' => '2026-01-01 00:00:00']],
    'cancel' => [['deleted_at' => '2026-01-01 00:00:00']],
])->throws(ErasureException::class)->group('INV-050', 'INV-051');

it('blocks upsert and increment', function () {
    expect(fn () => ErasureRequest::query()->increment('id'))->toThrow(ForbiddenOperationException::class)
        ->and(fn () => ErasureRequest::query()->upsert([], ['id']))->toThrow(ForbiddenOperationException::class);
})->group('INV-050');

it('keeps the guards for quiet saves, observers and incrementEach', function () {
    $request = ErasureRequest::factory()->create();

    $request->record_id = 'zzz';
    expect(fn () => $request->saveQuietly())->toThrow(ImmutableFieldException::class);

    ErasureRequest::updating(fn () => ErasureRequest::query()->update(['record_id' => 'HACK']));
    $other = ErasureRequest::factory()->create();
    $other->executed_at = now();
    expect(fn () => $other->save())->toThrow(ErasureException::class);

    expect(fn () => ErasureRequest::query()->incrementEach(['effective_at' => 1]))->toThrow(ForbiddenOperationException::class);
})->group('INV-050');

it('blocks truncate and insertOrIgnore', function () {
    ErasureRequest::factory()->create();

    expect(fn () => ErasureRequest::query()->truncate())->toThrow(ForbiddenOperationException::class)
        ->and(fn () => ErasureRequest::query()->insertOrIgnore([['id' => 'x']]))->toThrow(ForbiddenOperationException::class)
        ->and(ErasureRequest::query()->count())->toBe(1);
})->group('INV-050', 'INV-085');

it('does not let a model save execute, un-execute or cancel a request without the proper paths', function (string $field, mixed $value) {
    $request = ErasureRequest::factory()->executed()->create();

    $request->{$field} = $value;
    $request->save();
})->with([
    'cancel an executed request' => ['deleted_at', '2026-01-01 00:00:00'],
    'clear the execution' => ['executed_at', null],
    'lower the execution' => ['executed_at', '2001-01-01 00:00:00'],
])->throws(ErasureException::class)->group('INV-020', 'INV-036');

it('blocks updateOrInsert', function () {
    $request = ErasureRequest::factory()->create();

    expect(fn () => ErasureRequest::query()->updateOrInsert(['id' => $request->id], ['container' => 'hacked']))->toThrow(ForbiddenOperationException::class);
})->group('INV-050');

it('blocks touch on the builder', function () {
    $request = ErasureRequest::factory()->create();

    expect(fn () => ErasureRequest::query()->whereKey($request->id)->touch('deleted_at'))->toThrow(ForbiddenOperationException::class)
        ->and(fn () => ErasureRequest::query()->whereKey($request->id)->touch('executed_at'))->toThrow(ForbiddenOperationException::class)
        ->and($request->fresh()->deleted_at)->toBeNull();
})->group('INV-050', 'INV-020');
