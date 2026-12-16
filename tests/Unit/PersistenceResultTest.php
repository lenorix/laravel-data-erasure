<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\Registration\PersistenceResult;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function result(bool $enabled, int $destinations, array $failures, ?Throwable $db): PersistenceResult
{
    return new PersistenceResult((new RandomRecords(1))->record(), $enabled, $destinations, $failures, $db);
}

it('is fully persisted when everything was written', function () {
    $r = result(true, 2, [], null);

    expect($r->fullyPersisted())->toBeTrue()->and($r->degraded())->toBeFalse()->and($r->lost())->toBeFalse();
});

it('is degraded when only some journal destinations failed', function () {
    $r = result(true, 2, ['/a' => 'disk full'], null);

    expect($r->degraded())->toBeTrue()->and($r->journalPersisted())->toBeTrue()->and($r->lost())->toBeFalse();
});

it('survives a database failure thanks to the journal', function () {
    $r = result(true, 1, [], new RuntimeException('db down'));

    expect($r->degraded())->toBeTrue()->and($r->databasePersisted())->toBeFalse()->and($r->lost())->toBeFalse();
});

it('is lost when the journal and the database both failed', function () {
    expect(result(true, 2, ['/a' => 'x', '/b' => 'y'], new RuntimeException('db down'))->lost())->toBeTrue();
});

it('is lost when the journal is disabled and the database failed', function () {
    expect(result(false, 0, [], new RuntimeException('db down'))->lost())->toBeTrue();
});

it('is fine without journal when the database worked', function () {
    $r = result(false, 0, [], null);

    expect($r->fullyPersisted())->toBeTrue()->and($r->journalPersisted())->toBeTrue();
});
