<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasurePruned;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Retention\Pruner;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function seedRetention(string $journalDir): array
{
    $gen = new RandomRecords(50);
    $mk = fn (?string $executed, ?string $deleted) => withState($gen->record(), $executed, $deleted, '2000-01-01', '2000-01-01');

    $rows = [
        'executed_old' => $mk('2000-01-01', null),
        'executed_recent' => $mk('2026-01-01', null),
        'cancelled_old' => $mk(null, '2000-01-01'),
        'cancelled_recent' => $mk(null, '2026-01-01'),
        'both_old_deleted' => $mk('2026-01-01', '2000-01-01'),
        'both_recent_deleted' => $mk('2000-01-01', '2026-01-01'),
        'pending_ancient' => $mk(null, null),
    ];

    foreach ($rows as $record) {
        ErasureRequest::query()->forceCreate($record->toModelAttributes());
    }

    writeSource($journalDir.'/erasure-log.jsonl', array_values($rows));

    return $rows;
}

it('removes only requests whose retention expired, from the database and the journal', function () {
    Event::fake([ErasurePruned::class]);
    $rows = seedRetention($this->journalDir);

    $result = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    $remaining = ErasureRequest::withTrashed()->pluck('id')->all();
    $inJournal = collect($this->journalLines())->pluck('id')->all();
    $kept = [$rows['executed_recent']->id, $rows['cancelled_recent']->id, $rows['both_recent_deleted']->id, $rows['pending_ancient']->id];

    expect($result->deleted)->toBe(3)
        ->and($result->hasErrors())->toBeFalse()
        ->and($remaining)->toEqualCanonicalizing($kept)
        ->and($inJournal)->toEqualCanonicalizing($kept);

    Event::assertDispatched(ErasurePruned::class, fn ($e) => $e->count === 3);
})->group('INV-082', 'INV-083', 'INV-084', 'INV-085', 'INV-086', 'INV-080');

it('counts the retention of an executed and cancelled request from the cancellation', function () {
    $rows = seedRetention($this->journalDir);

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect(ErasureRequest::withTrashed()->find($rows['both_recent_deleted']->id))->not->toBeNull()
        ->and(ErasureRequest::withTrashed()->find($rows['both_old_deleted']->id))->toBeNull();
})->group('INV-084');

it('a dry run changes nothing in the database nor in the journal', function () {
    seedRetention($this->journalDir);
    $journal = file_get_contents($this->journalDir.'/erasure-log.jsonl');
    $state = dbState();

    $result = app(Pruner::class)->prune(true, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($result->dryRun)->toBeTrue()
        ->and($result->eligible)->toBe(3)
        ->and($result->deleted)->toBe(3)
        ->and($result->journalRemoved)->toBe(3)
        ->and(dbState())->toBe($state)
        ->and(file_get_contents($this->journalDir.'/erasure-log.jsonl'))->toBe($journal);
})->group('INV-094');

it('does nothing when retention is disabled', function () {
    config()->set('data-erasure.retention.years', null);
    seedRetention($this->journalDir);

    $result = app(Pruner::class)->prune(false, CarbonImmutable::parse('2100-01-01', 'UTC'));

    expect($result->deleted)->toBe(0)->and(ErasureRequest::withTrashed()->count())->toBe(7);
})->group('INV-093');

it('removes from the journal what the database already considers expired', function () {
    $gen = new RandomRecords(60);
    $base = withState($gen->record(), null, null, '2000-01-01', '2000-01-01');
    ErasureRequest::query()->forceCreate(withState($base, executed: '2000-06-01')->toModelAttributes());
    writeSource($this->journalDir.'/erasure-log.jsonl', [$base]); // the journal only knows the pending state

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect(ErasureRequest::withTrashed()->count())->toBe(0)->and($this->journalLines())->toBe([]);
})->group('INV-086', 'INV-091');

it('does not remove anything from the database when a journal cannot be compacted', function () {
    $rows = seedRetention($this->journalDir);
    $path = $this->journalDir.'/erasure-log.jsonl';
    file_put_contents($path, $rows['pending_ancient']->toJsonLine()."\n".withState($rows['pending_ancient'], executed: '2026-01-01')->toJsonLine()."\n");
    $other = ErasureRecord::make(
        $rows['pending_ancient']->id, 'other', 'users', null, '1', $rows['pending_ancient']->strategy, $rows['pending_ancient']->payload,
        $rows['pending_ancient']->effectiveAt, null, at('2000-01-01'), at('2000-01-01'), null,
    );
    file_put_contents($path, $other->toJsonLine()."\n", FILE_APPEND); // identity conflict: compaction refuses

    $result = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($result->hasErrors())->toBeTrue()->and($result->deleted)->toBe(0)->and(ErasureRequest::withTrashed()->count())->toBe(7);
})->group('INV-089', 'INV-048');

it('does not remove a request that gained a newer execution after it was selected', function () {
    $gen = new RandomRecords(61);
    $record = withState($gen->record(), executed: '2000-01-01', created: '2000-01-01');
    $row = ErasureRequest::query()->forceCreate($record->toModelAttributes());

    // A replay executed it again today: its retention starts over.
    ErasureRequest::withinPackageOperation(fn () => $row->forceFill(['executed_at' => '2026-12-19 00:00:00'])->save());

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect(ErasureRequest::withTrashed()->find($row->id))->not->toBeNull();
})->group('INV-048');

it('exposes erasure:prune with a dry run', function () {
    seedRetention($this->journalDir);
    $this->travelTo(CarbonImmutable::parse('2026-12-20', 'UTC'));

    $this->artisan('erasure:prune --dry-run')->expectsOutputToContain('3 request(s) would be removed from the database and 3 from 1 journal(s)')->assertExitCode(0);
    expect(ErasureRequest::withTrashed()->count())->toBe(7);

    $this->artisan('erasure:prune')->expectsOutputToContain('Removed 3')->assertExitCode(0);
    expect(ErasureRequest::withTrashed()->count())->toBe(4);
})->group('INV-094');

it('distinguishes cancellation from pruning', function () {
    $request = ErasureRequest::factory()->create();
    $request->delete();

    expect(ErasureRequest::withTrashed()->find($request->id))->not->toBeNull()
        ->and(ErasureRequest::query()->find($request->id))->toBeNull();
})->group('INV-095');

it('does not drop from the journal a request the database keeps within retention', function () {
    $gen = new RandomRecords(70);
    $base = withState($gen->record(), null, null, '2020-01-01', '2020-01-01');
    ErasureRequest::query()->forceCreate(withState($base, executed: '2000-01-01', deleted: '2026-01-01')->toModelAttributes());
    writeSource($this->journalDir.'/erasure-log.jsonl', [withState($base, executed: '2000-01-01')]);

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($this->journalLines())->toHaveCount(1)->and(ErasureRequest::withTrashed()->count())->toBe(1);
})->group('INV-087');

it('carries over lines it does not understand instead of discarding them', function () {
    $path = $this->journalDir.'/erasure-log.jsonl';
    $keep = withState((new RandomRecords(71))->record(), null, null, '2026-01-01', '2026-01-01');
    writeSource($path, [$keep]);
    file_put_contents($path, "{\"version\":2,\"id\":\"future\"}\n", FILE_APPEND);

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect(file_get_contents($path))->toContain('"version":2')->and(lineCount($path))->toBe(2);
})->group('INV-087');

it('keeps the journal line and the row when the journal knows a newer execution than the table', function () {
    $base = withState((new RandomRecords(80))->record(), null, null, '2000-01-01', '2000-01-01');
    ErasureRequest::query()->forceCreate(withState($base, executed: '2001-01-01')->toModelAttributes());
    // The journal write of a recent execution succeeded, the table write did not.
    writeSource($this->journalDir.'/erasure-log.jsonl', [withState($base, executed: '2026-06-01')]);

    $result = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($this->journalLines())->toHaveCount(1)
        ->and($this->journalLines()[0]['executed_at'])->toStartWith('2026-06-01')
        ->and(ErasureRequest::withTrashed()->count())->toBe(1)
        ->and($result->deleted)->toBe(0);
})->group('INV-087', 'INV-090');

it('keeps the only journal record of an execution while the table row is still pending', function () {
    $base = withState((new RandomRecords(81))->record(), null, null, '2000-01-01', '2000-01-01');
    ErasureRequest::query()->forceCreate($base->toModelAttributes());
    writeSource($this->journalDir.'/erasure-log.jsonl', [withState($base, executed: '2001-01-01')]);

    app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($this->journalLines())->toHaveCount(1)
        ->and(ErasureRequest::withTrashed()->count())->toBe(1);
})->group('INV-087');
