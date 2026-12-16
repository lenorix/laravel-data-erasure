<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function sampleRecord(array $override = []): ErasureRecord
{
    $a = array_merge([
        'id' => '01j9zk3m4n5p6q7r8s9t0v1w2x',
        'connection' => 'mysql',
        'container' => 'users',
        'model' => 'App\\Models\\User',
        'recordId' => '42',
        'strategy' => ErasureStrategy::Delete,
        'payload' => ['key' => 'id'],
        'effectiveAt' => CarbonImmutable::parse('2026-12-20T00:00:00Z'),
        'executedAt' => null,
        'createdAt' => CarbonImmutable::parse('2026-12-16T10:00:00Z'),
        'updatedAt' => CarbonImmutable::parse('2026-12-16T10:00:00Z'),
        'deletedAt' => null,
    ], $override);

    return ErasureRecord::make(...$a);
}

it('round-trips through a JSON line for random records', function () {
    for ($seed = 1; $seed <= 200; $seed++) {
        $record = (new RandomRecords($seed))->record();
        $back = ErasureRecord::fromJsonLine($record->toJsonLine());

        expect($back->equals($record))->toBeTrue("seed {$seed}");
        expect($back->toJsonLine())->toBe($record->toJsonLine(), "seed {$seed}");
    }
})->group('INV-004');

it('writes one line without newlines and with the format version', function () {
    $line = sampleRecord(['recordId' => "with\u{2028}separator"])->toJsonLine();

    expect($line)->not->toContain("\n")
        ->and(json_decode($line, true)['version'])->toBe(1)
        ->and(array_keys(json_decode($line, true)))->toBe([
            'version', 'id', 'connection', 'container', 'model', 'record_id', 'strategy', 'payload',
            'effective_at', 'executed_at', 'created_at', 'updated_at', 'deleted_at',
        ]);
})->group('INV-003');

it('writes UTC dates with second precision', function () {
    $record = sampleRecord(['effectiveAt' => CarbonImmutable::parse('2026-12-20T09:00:00.987+09:00')]);

    expect($record->toArray()['effective_at'])->toBe('2026-12-20T00:00:00Z');
})->group('INV-008');

it('normalizes the ULID to lowercase', function () {
    expect(sampleRecord(['id' => strtoupper('01j9zk3m4n5p6q7r8s9t0v1w2x')])->id)->toBe('01j9zk3m4n5p6q7r8s9t0v1w2x');
});

it('ignores unknown keys such as the reserved hash', function () {
    $data = sampleRecord()->toArray() + ['hash' => 'abc', 'future' => 1];

    expect(ErasureRecord::fromArray($data)->equals(sampleRecord()))->toBeTrue();
})->group('INV-092');

it('accepts offsets and fractional seconds when reading', function () {
    $data = sampleRecord()->toArray();
    $data['effective_at'] = '2026-12-20T09:00:00.500+09:00';

    expect(ErasureRecord::fromArray($data)->effectiveAt->toIso8601ZuluString())->toBe('2026-12-20T00:00:00Z');
});

it('rejects malformed lines', function (string $line) {
    ErasureRecord::fromJsonLine($line);
})->with([
    'not json' => ['{"version":1'],
    'a list' => ['[1,2,3]'],
    'a scalar' => ['42'],
    'empty' => [''],
])->throws(InvalidErasureRecordException::class)->group('INV-005');

it('rejects invalid values', function (string $key, mixed $value) {
    $data = sampleRecord()->toArray();
    $data[$key] = $value;

    ErasureRecord::fromArray($data);
})->with([
    'future version' => ['version', 2],
    'no version' => ['version', null],
    'bad ulid' => ['id', 'not-a-ulid'],
    'bad connection' => ['connection', 'a b'],
    'bad container' => ['container', 'users; drop table x'],
    'bad strategy' => ['strategy', 'explode'],
    'bad date' => ['effective_at', 'yesterday'],
    'date without zone' => ['effective_at', '2026-12-20T00:00:00'],
    'empty record id' => ['record_id', ''],
    'control chars in record id' => ['record_id', "a\nb"],
    'record id too long' => ['record_id', str_repeat('a', 192)],
    'payload not object' => ['payload', 'text'],
    'unknown payload key' => ['payload', ['key' => 'id', 'extra' => 1]],
    'bad payload key' => ['payload', ['key' => 'id; --']],
    'executed not string' => ['executed_at', 5],
])->throws(InvalidErasureRecordException::class)->group('INV-005');

it('requires every field', function () {
    $data = sampleRecord()->toArray();
    unset($data['deleted_at']);

    ErasureRecord::fromArray($data);
})->throws(InvalidErasureRecordException::class)->group('INV-005');

it('validates the redact payload', function (?array $payload) {
    sampleRecord(['strategy' => ErasureStrategy::Redact, 'payload' => $payload]);
})->with([
    'no payload' => [null],
    'no columns' => [['key' => 'id']],
    'empty columns' => [['key' => 'id', 'columns' => []]],
    'list of columns' => [['key' => 'id', 'columns' => ['email']]],
    'bad column name' => [['key' => 'id', 'columns' => ['e-mail' => null]]],
    'array value' => [['key' => 'id', 'columns' => ['email' => ['x']]]],
])->throws(InvalidErasureRecordException::class);

it('accepts a delete request without payload and any custom payload', function () {
    expect(sampleRecord(['payload' => null])->payload)->toBeNull()
        ->and(sampleRecord(['strategy' => ErasureStrategy::Custom, 'payload' => ['anything' => ['goes' => true]]])->strategy)->toBe(ErasureStrategy::Custom);
});

it('rejects an oversized payload', function () {
    sampleRecord(['strategy' => ErasureStrategy::Custom, 'payload' => ['blob' => str_repeat('x', ErasureRecord::MAX_PAYLOAD_BYTES)]]);
})->throws(InvalidErasureRecordException::class);

it('compares identity ignoring payload key order', function () {
    $a = sampleRecord(['strategy' => ErasureStrategy::Custom, 'payload' => ['a' => 1, 'b' => 2]]);
    $b = sampleRecord(['strategy' => ErasureStrategy::Custom, 'payload' => ['b' => 2, 'a' => 1]]);

    expect($a->hasSameIdentityAs($b))->toBeTrue();
});

it('names the differing identity fields', function () {
    $other = sampleRecord(['recordId' => '43', 'container' => 'accounts']);

    expect(sampleRecord()->differingIdentityFields($other))->toBe(['container', 'record_id']);
})->group('INV-050');

it('tells a null model from an empty one', function () {
    expect(sampleRecord(['model' => null])->hasSameIdentityAs(sampleRecord(['model' => 'App\\Models\\User'])))->toBeFalse();
});

it('converts to and from the Eloquent model without losing data', function () {
    for ($seed = 1; $seed <= 50; $seed++) {
        $record = (new RandomRecords($seed))->record();

        $request = ErasureRequest::query()->forceCreate($record->toModelAttributes());
        $fresh = ErasureRequest::withTrashed()->findOrFail($request->id);

        expect(ErasureRecord::fromModel($fresh)->equals($record))->toBeTrue("seed {$seed}");
    }
})->group('INV-004', 'INV-008');
