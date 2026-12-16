<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Exceptions\InvalidConfigurationException;

function erasureConfig(): ErasureConfig
{
    return app(ErasureConfig::class);
}

it('has the defaults of the specification', function () {
    config()->set('data-erasure.journal', (require __DIR__.'/../../config/data-erasure.php')['journal']);

    expect(erasureConfig()->connectionName())->toBeNull()
        ->and(erasureConfig()->tableName())->toBe('erasure_requests')
        ->and(erasureConfig()->journalEnabled())->toBeTrue()
        ->and(erasureConfig()->fsync())->toBeTrue()
        ->and(erasureConfig()->retentionYears())->toBe(20)
        ->and(erasureConfig()->journalPath())->toBe(storage_path('erasure/erasure-log.jsonl'));
})->group('INV-078', 'INV-079');

it('reads runtime changes', function () {
    config()->set('data-erasure.retention.years', 5);
    config()->set('data-erasure.database.connection', 'other');

    expect(erasureConfig()->retentionYears())->toBe(5)
        ->and(erasureConfig()->connectionName())->toBe('other');
})->group('INV-078');

it('disables pruning when retention years is null', function () {
    config()->set('data-erasure.retention.years', null);

    expect(erasureConfig()->retentionYears())->toBeNull();
})->group('INV-093');

it('rejects an enabled journal without a path', function () {
    config()->set('data-erasure.journal.path', null);

    erasureConfig()->journalPath();
})->throws(InvalidConfigurationException::class);

it('needs no path when the journal is disabled', function () {
    config()->set('data-erasure.journal.enabled', false);
    config()->set('data-erasure.journal.path', null);

    expect(erasureConfig()->journalPath())->toBeNull();
});

it('rejects invalid values', function (string $key, mixed $value, string $method) {
    config()->set($key, $value);

    erasureConfig()->{$method}();
})->with([
    'bad table' => ['data-erasure.database.table', 'bad name;', 'tableName'],
    'bad retention' => ['data-erasure.retention.years', 0, 'retentionYears'],
    'bad retention type' => ['data-erasure.retention.years', 'twenty', 'retentionYears'],
    'bad path' => ['data-erasure.journal.path', 42, 'journalPath'],
    'bad connection' => ['data-erasure.database.connection', 12, 'connectionName'],
])->throws(InvalidConfigurationException::class);
