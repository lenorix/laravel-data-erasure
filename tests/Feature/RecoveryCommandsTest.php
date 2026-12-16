<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function sampleSource(string $path, int $seed = 1)
{
    $record = (new RandomRecords($seed))->record()->withState(null, null, at('2026-01-01'), at('2026-01-01'));
    writeSource($path, [$record]);

    return $record;
}

it('imports files, prints the metrics and reminds to run replay', function () {
    $record = sampleSource($this->journalDir.'/in.jsonl');

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/in.jsonl']])
        ->expectsOutputToContain('erasure:replay')
        ->assertExitCode(0);

    expect(ErasureRequest::query()->find($record->id))->not->toBeNull();
})->group('INV-041', 'INV-065');

it('does not show the replay reminder when nothing changed', function () {
    sampleSource($this->journalDir.'/in.jsonl');
    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/in.jsonl']])->run();

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/in.jsonl']])
        ->doesntExpectOutputToContain('erasure:replay')
        ->assertExitCode(0);
});

it('imports several files', function () {
    sampleSource($this->journalDir.'/a.jsonl', 1);
    sampleSource($this->journalDir.'/b.jsonl', 2);

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/a.jsonl', $this->journalDir.'/b.jsonl']])->assertExitCode(0);

    expect(ErasureRequest::query()->count())->toBe(2);
})->group('INV-037');

it('exits with an error on a missing file', function () {
    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/nope.jsonl']])->assertExitCode(1);
})->group('INV-039');

it('exits with an error on invalid lines but still imports the valid ones', function () {
    $record = sampleSource($this->journalDir.'/in.jsonl');
    file_put_contents($this->journalDir.'/in.jsonl', "garbage\n", FILE_APPEND);

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/in.jsonl']])->assertExitCode(1);

    expect(ErasureRequest::query()->find($record->id))->not->toBeNull();
})->group('INV-039', 'INV-065');

it('exits with an error on identity conflicts', function () {
    $record = sampleSource($this->journalDir.'/in.jsonl');
    ErasureRequest::query()->forceCreate(array_merge($record->toModelAttributes(), ['record_id' => 'different']));

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/in.jsonl']])->assertExitCode(1);
})->group('INV-039', 'INV-052');

it('only warns, without failing, when a request is executed and cancelled', function () {
    $base = sampleSource($this->journalDir.'/a.jsonl');
    writeSource($this->journalDir.'/b.jsonl', [withState($base, executed: '2026-06-01'), withState($base, deleted: '2026-06-02')]);

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/b.jsonl']])
        ->expectsOutputToContain('cancellation prevails')
        ->assertExitCode(0);
})->group('INV-020');

it('exports to a file', function () {
    ErasureRequest::factory()->count(2)->create();

    $this->artisan('erasure:export', ['path' => $this->journalDir.'/out/export.jsonl'])->expectsOutputToContain('Exported 2')->assertExitCode(0);

    expect(lineCount($this->journalDir.'/out/export.jsonl'))->toBe(2);
});

it('exports to a disk', function () {
    Storage::fake('backups');
    ErasureRequest::factory()->create();

    $this->artisan('erasure:export', ['path' => 'erasure.jsonl', '--disk' => 'backups'])->assertExitCode(0);

    expect(Storage::disk('backups')->exists('erasure.jsonl'))->toBeTrue();
});

it('exits with an error when the export cannot be written', function () {
    mkdir($this->journalDir.'/out', 0775, true);
    mkdir($this->journalDir.'/out/export.jsonl');

    $this->artisan('erasure:export', ['path' => $this->journalDir.'/out/export.jsonl'])->assertExitCode(1);
})->group('INV-039');

it('round-trips an export through import', function () {
    $request = ErasureRequest::factory()->executed()->create();
    $this->artisan('erasure:export', ['path' => $this->journalDir.'/e.jsonl'])->run();
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->forceDelete());

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/e.jsonl']])->assertExitCode(0);

    expect(ErasureRecord::fromModel(ErasureRequest::findOrFail($request->id))->executedAt)->not->toBeNull();
})->group('INV-040', 'INV-055');
