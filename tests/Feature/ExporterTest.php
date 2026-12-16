<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Recovery\Exporter;
use Lenorix\LaravelDataErasure\Recovery\Importer;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function seedAll(): array
{
    $gen = new RandomRecords(77);
    $records = [];

    foreach ([[null, null], ['2026-06-01', null], [null, '2026-06-02'], ['2026-06-01', '2026-06-03']] as $i => [$e, $d]) {
        $records[] = withState($gen->record(), $e, $d, '2026-01-01', '2026-06-03');
    }

    foreach ($records as $record) {
        ErasureRequest::query()->forceCreate($record->toModelAttributes());
    }

    return $records;
}

it('exports pending, executed and cancelled requests keeping both dates', function () {
    $records = seedAll();
    $path = $this->journalDir.'/export/all.jsonl';

    $count = app(Exporter::class)->export($path);
    $lines = array_map(fn ($l) => ErasureRecord::fromJsonLine($l), file($path, FILE_IGNORE_NEW_LINES));

    expect($count)->toBe(4)->and($lines)->toHaveCount(4);

    foreach ($records as $i => $record) {
        $exported = collect($lines)->first(fn ($l) => $l->id === $record->id);
        expect($exported->equals($record))->toBeTrue();
    }

    expect(collect($lines)->first(fn ($l) => $l->isExecuted() && $l->isCancelled()))->not->toBeNull();
})->group('INV-055', 'INV-076');

it('replaces an existing export atomically and leaves no temporary files', function () {
    seedAll();
    $path = $this->journalDir.'/export/all.jsonl';
    mkdir(dirname($path), 0775, true);
    file_put_contents($path, "old\n");

    app(Exporter::class)->export($path);

    expect(file_get_contents($path))->not->toContain('old')
        ->and(glob(dirname($path).'/*.tmp'))->toBe([]);
});

it('keeps the previous export when writing fails', function () {
    $path = $this->journalDir.'/export/all.jsonl';
    mkdir($path, 0775, true); // a directory: the final rename must fail

    expect(fn () => app(Exporter::class)->export($path))->toThrow(JournalException::class)
        ->and(glob(dirname($path).'/*.tmp'))->toBe([]);
});

it('exports to a Laravel disk', function () {
    Storage::fake('backups');
    seedAll();

    $count = app(Exporter::class)->exportToDisk('backups', 'erasure/export.jsonl');

    expect($count)->toBe(4)->and(Storage::disk('backups')->exists('erasure/export.jsonl'))->toBeTrue();
});

it('restores everything after losing the database: export then import into an empty one', function () {
    $records = seedAll();
    $path = $this->journalDir.'/export/all.jsonl';
    app(Exporter::class)->export($path);

    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->forceDelete());
    expect(ErasureRequest::withTrashed()->count())->toBe(0);

    $result = app(Importer::class)->import([$path]);

    expect($result->inserted)->toBe(4)->and($result->hasErrors())->toBeFalse();

    foreach ($records as $record) {
        expect(ErasureRecord::fromModel(ErasureRequest::withTrashed()->findOrFail($record->id))->equals($record))->toBeTrue();
    }

    expect(app(Importer::class)->import([$path])->unchanged)->toBe(4);
})->group('INV-038', 'INV-040', 'INV-055');

it('streams a large table without loading it in memory', function () {
    $gen = new RandomRecords(5);

    for ($i = 0; $i < 1500; $i++) {
        ErasureRequest::query()->forceCreate($gen->record()->toModelAttributes());
    }

    gc_collect_cycles();
    $before = memory_get_usage();
    $count = app(Exporter::class)->export($this->journalDir.'/big.jsonl');

    expect($count)->toBe(1500)->and(memory_get_usage() - $before)->toBeLessThan(8_000_000);
})->group('INV-066');
