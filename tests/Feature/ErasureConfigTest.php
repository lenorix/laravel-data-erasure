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
        ->and(erasureConfig()->journalPaths())->toBe([storage_path('erasure/erasure-log.jsonl')]);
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

it('accepts several journal destinations and removes duplicates', function () {
    config()->set('data-erasure.journal.paths', ['/a/log.jsonl', '/b/log.jsonl', '/a/log.jsonl']);

    expect(erasureConfig()->journalPaths())->toBe(['/a/log.jsonl', '/b/log.jsonl']);
});

it('resolves a local disk destination', function () {
    config()->set('filesystems.disks.erasure', ['driver' => 'local', 'root' => '/tmp/erasure-disk']);
    config()->set('data-erasure.journal.paths', [['disk' => 'erasure', 'path' => 'sub/log.jsonl']]);

    expect(erasureConfig()->journalPaths())->toBe(['/tmp/erasure-disk/sub/log.jsonl']);
});

it('rejects remote disks as journal destinations', function () {
    config()->set('filesystems.disks.remote', ['driver' => 's3']);
    config()->set('data-erasure.journal.paths', [['disk' => 'remote', 'path' => 'log.jsonl']]);

    erasureConfig()->journalPaths();
})->throws(InvalidConfigurationException::class);

it('rejects an enabled journal without destinations', function () {
    config()->set('data-erasure.journal.paths', []);

    erasureConfig()->journalPaths();
})->throws(InvalidConfigurationException::class);

it('allows an empty destination list when the journal is disabled', function () {
    config()->set('data-erasure.journal.enabled', false);
    config()->set('data-erasure.journal.paths', []);

    expect(erasureConfig()->journalPaths())->toBe([]);
});

it('rejects invalid values', function (string $key, mixed $value, string $method) {
    config()->set($key, $value);

    erasureConfig()->{$method}();
})->with([
    'bad table' => ['data-erasure.database.table', 'bad name;', 'tableName'],
    'bad retention' => ['data-erasure.retention.years', 0, 'retentionYears'],
    'bad retention type' => ['data-erasure.retention.years', 'twenty', 'retentionYears'],
    'bad path entry' => ['data-erasure.journal.paths', [42], 'journalPaths'],
    'bad connection' => ['data-erasure.database.connection', 12, 'connectionName'],
])->throws(InvalidConfigurationException::class);
