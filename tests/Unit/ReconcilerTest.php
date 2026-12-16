<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function merged(ErasureRecord $a, ErasureRecord $b): ErasureRecord
{
    $result = (new Reconciler)->merge($a, $b);

    expect($result->hasConflict())->toBeFalse();

    return $result->record;
}

/** @return list<array{RandomRecords, ErasureRecord, ErasureRecord, ErasureRecord}> */
function triples(int $count = 300): array
{
    $triples = [];

    for ($seed = 1; $seed <= $count; $seed++) {
        $gen = new RandomRecords($seed);
        $a = $gen->record();
        $triples[] = [$gen, $a, $gen->variantOf($a), $gen->variantOf($a)];
    }

    return $triples;
}

it('is idempotent', function () {
    foreach (triples() as [$gen, $a, $b]) {
        $once = merged($a, $b);

        expect(merged($once, $b)->equals($once))->toBeTrue("seed {$gen->seed}")
            ->and(merged($once, $once)->equals($once))->toBeTrue("seed {$gen->seed}");
    }
})->group('INV-077', 'INV-070');

it('is commutative', function () {
    foreach (triples() as [$gen, $a, $b]) {
        expect(merged($a, $b)->equals(merged($b, $a)))->toBeTrue("seed {$gen->seed}");
    }
})->group('INV-003', 'INV-070', 'INV-077');

it('is associative', function () {
    foreach (triples() as [$gen, $a, $b, $c]) {
        expect(merged(merged($a, $b), $c)->equals(merged($a, merged($b, $c))))->toBeTrue("seed {$gen->seed}");
    }
})->group('INV-003', 'INV-070', 'INV-077');

it('gives the same result in any order of many sources', function () {
    foreach (triples(100) as [$gen, $a, $b, $c]) {
        $expected = (new Reconciler)->mergeAll([$a, $b, $c])->record;

        foreach ([[$c, $b, $a], [$b, $a, $c], [$b, $c, $a]] as $order) {
            expect((new Reconciler)->mergeAll($order)->record->equals($expected))->toBeTrue("seed {$gen->seed}");
        }
    }
})->group('INV-003', 'INV-070', 'INV-071', 'INV-072', 'INV-073');

it('never loses the executed date, never moves it back and keeps the cancellation', function () {
    foreach (triples() as [$gen, $a, $b]) {
        $result = merged($a, $b);

        if ($a->executedAt !== null || $b->executedAt !== null) {
            expect($result->executedAt)->not->toBeNull("seed {$gen->seed}")
                ->and($result->executedAt->greaterThanOrEqualTo($a->executedAt ?? $result->executedAt))->toBeTrue()
                ->and($result->executedAt->greaterThanOrEqualTo($b->executedAt ?? $result->executedAt))->toBeTrue();
        }

        if ($a->deletedAt !== null || $b->deletedAt !== null) {
            expect($result->deletedAt)->not->toBeNull("seed {$gen->seed}")
                ->and($result->deletedAt->lessThanOrEqualTo($a->deletedAt ?? $result->deletedAt))->toBeTrue()
                ->and($result->deletedAt->lessThanOrEqualTo($b->deletedAt ?? $result->deletedAt))->toBeTrue();
        }

        expect($result->createdAt->lessThanOrEqualTo(min($a->createdAt, $b->createdAt)))->toBeTrue()
            ->and($result->updatedAt->greaterThanOrEqualTo(max($a->updatedAt, $b->updatedAt)))->toBeTrue();
    }
})->group('INV-036', 'INV-062', 'INV-019', 'INV-074');

it('does not alter identity fields', function () {
    foreach (triples(100) as [$gen, $a, $b]) {
        expect(merged($a, $b)->hasSameIdentityAs($a))->toBeTrue("seed {$gen->seed}");
    }
})->group('INV-050');

it('reports a change only when the result differs from the existing one', function () {
    foreach (triples() as [$gen, $a, $b]) {
        $result = (new Reconciler)->merge($a, $b);

        expect($result->changed)->toBe(! $result->record->equals($a), "seed {$gen->seed}");
        expect((new Reconciler)->merge($result->record, $b)->changed)->toBeFalse("seed {$gen->seed}");
    }
});

it('keeps an executed and cancelled request with both dates', function () {
    $gen = new RandomRecords(7);
    $base = $gen->record();
    $executed = $base->withState($base->createdAt->addDay(), null, $base->createdAt, $base->createdAt);
    $cancelled = $base->withState(null, $base->createdAt->addDays(2), $base->createdAt, $base->createdAt);

    $result = merged($executed, $cancelled);

    expect($result->executedAt?->equalTo($base->createdAt->addDay()))->toBeTrue()
        ->and($result->deletedAt?->equalTo($base->createdAt->addDays(2)))->toBeTrue();
})->group('INV-020', 'INV-074');

it('refuses to merge different identities and names the fields', function () {
    $a = (new RandomRecords(3))->record();
    $other = ErasureRecord::make(
        id: $a->id, connection: $a->connection, container: $a->container, model: $a->model,
        recordId: $a->recordId.'9', strategy: ErasureStrategy::Custom, payload: ['x' => 1],
        effectiveAt: $a->effectiveAt, executedAt: null, createdAt: $a->createdAt, updatedAt: $a->updatedAt, deletedAt: null,
    );

    $result = (new Reconciler)->merge($a, $other);

    expect($result->hasConflict())->toBeTrue()
        ->and($result->record)->toBeNull()
        ->and($result->conflictingFields)->toContain('record_id', 'strategy', 'payload');
})->group('INV-005', 'INV-006');

it('returns null when merging nothing and stops at the first conflict', function () {
    $a = (new RandomRecords(4))->record();
    $other = ErasureRecord::make(
        id: $a->id, connection: 'other', container: $a->container, model: $a->model,
        recordId: $a->recordId, strategy: $a->strategy, payload: $a->payload,
        effectiveAt: $a->effectiveAt, executedAt: null, createdAt: $a->createdAt, updatedAt: $a->updatedAt, deletedAt: null,
    );

    expect((new Reconciler)->mergeAll([]))->toBeNull()
        ->and((new Reconciler)->mergeAll([$a, $other, $a])->hasConflict())->toBeTrue();
});
