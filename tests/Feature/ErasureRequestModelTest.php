<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

it('creates the table with every column of the specification', function () {
    expect(Schema::getColumnListing('erasure_requests'))->toEqualCanonicalizing([
        'id', 'group_id', 'connection', 'container', 'model', 'record_id', 'strategy', 'payload',
        'effective_at', 'executed_at', 'created_at', 'updated_at', 'deleted_at',
    ]);
})->group('INV-044', 'INV-049');

it('creates the indexes of the specification', function () {
    $indexed = collect(Schema::getIndexes('erasure_requests'))->map(fn (array $i) => $i['columns']);

    expect($indexed->all())->toContain(['deleted_at', 'executed_at', 'effective_at'])
        ->toContain(['connection', 'container', 'record_id'])
        ->toContain(['executed_at']);
});

it('has no foreign keys towards the affected records', function () {
    expect(Schema::getForeignKeys('erasure_requests'))->toBe([]);
})->group('INV-044');

it('generates lowercase ULIDs that are unique per request', function () {
    $a = ErasureRequest::factory()->create();
    $b = ErasureRequest::factory()->create(['record_id' => $a->record_id]);

    expect($a->id)->toHaveLength(26)->toBe(strtolower($a->id))
        ->and($a->id)->not->toBe($b->id);
})->group('INV-001', 'INV-024');

it('round-trips every attribute', function () {
    $request = ErasureRequest::factory()->create([
        'strategy' => ErasureStrategy::Redact,
        'payload' => ['key' => 'id', 'columns' => ['email' => null]],
    ]);

    $fresh = ErasureRequest::query()->findOrFail($request->id);

    expect($fresh->strategy)->toBe(ErasureStrategy::Redact)
        ->and($fresh->payload)->toBe(['key' => 'id', 'columns' => ['email' => null]])
        ->and($fresh->effective_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->executed_at)->toBeNull();
});

it('stores dates in UTC whatever the application timezone is', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Asia/Tokyo');

    try {
        $local = CarbonImmutable::parse('2026-12-20 09:00:00', 'Asia/Tokyo');
        $request = ErasureRequest::factory()->create(['effective_at' => $local, 'executed_at' => $local]);

        $raw = DB::table('erasure_requests')->where('id', $request->id)->first();

        expect($raw->effective_at)->toBe('2026-12-20 00:00:00')
            ->and($raw->executed_at)->toBe('2026-12-20 00:00:00');

        $fresh = ErasureRequest::query()->findOrFail($request->id);

        expect($fresh->effective_at->timezoneName)->toBe('UTC')
            ->and($fresh->effective_at->toIso8601ZuluString())->toBe('2026-12-20T00:00:00Z');
    } finally {
        date_default_timezone_set($previous);
    }
});

it('drops sub-second precision', function () {
    $request = ErasureRequest::factory()->create([
        'effective_at' => CarbonImmutable::parse('2026-12-20 00:00:00.987654', 'UTC'),
    ]);

    expect($request->fresh()->effective_at->microsecond)->toBe(0);
});

it('does not stamp dates on its own', function () {
    $request = ErasureRequest::factory()->create();
    $before = $request->updated_at;

    CarbonImmutable::setTestNow($before->addDay());
    $request->update(['record_id' => $request->record_id, 'updated_at' => $before->addHours(2)]);
    CarbonImmutable::setTestNow();

    expect($request->fresh()->updated_at->equalTo($before->addHours(2)))->toBeTrue();
});

it('uses the configured table and connection', function () {
    config()->set('data-erasure.database.table', 'custom_erasures');

    expect((new ErasureRequest)->getTable())->toBe('custom_erasures');

    config()->set('data-erasure.database.connection', 'other');

    expect((new ErasureRequest)->getConnectionName())->toBe('other');
});
