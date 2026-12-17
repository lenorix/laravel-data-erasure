<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Journal\JournalReader;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Recovery\Repairer;
use Lenorix\LaravelDataErasure\Support\ImportLock;

function repairer(): Repairer
{
    return app(Repairer::class);
}

/** A registration that reached the journal but not the database. */
function registerWithDatabaseDown(): string
{
    Schema::rename('erasure_requests', 'erasure_requests_off');
    $result = LaravelDataErasure::table('users')->whereKey('9')->register();
    Schema::rename('erasure_requests_off', 'erasure_requests');

    return $result->record->id;
}

/** A registration that reached the database but not the journal. */
function registerWithJournalDown(string $directory): string
{
    $path = $directory.'/erasure-log.jsonl';
    mkdir($directory, 0775, true);
    mkdir($path);
    $result = LaravelDataErasure::table('users')->whereKey('7')->register();
    rmdir($path);

    return $result->record->id;
}

it('completes the database from the journal after a degraded registration, keeping the ULID', function () {
    $id = registerWithDatabaseDown();

    expect(ErasureRequest::query()->count())->toBe(0);

    $result = repairer()->repair();

    expect($result->database)->toBe(1)->and($result->journal)->toBe(0)->and($result->complete())->toBeTrue()
        ->and(ErasureRequest::query()->sole()->id)->toBe($id)
        ->and($this->journalLines())->toHaveCount(1);
})->group('INV-060');

it('completes the journal from the database after a degraded registration', function () {
    $id = registerWithJournalDown(config('data-erasure.journal.path') ? dirname((string) config('data-erasure.journal.path')) : '');

    expect($this->journalLines())->toBe([]);

    $result = repairer()->repair();

    expect($result->journal)->toBe(1)->and($result->database)->toBe(0)
        ->and($this->journalLines())->toHaveCount(1)
        ->and($this->journalLines()[0]['id'])->toBe($id);
});

it('repairs nothing twice and writes nothing when both sides agree', function () {
    registerWithDatabaseDown();
    repairer()->repair();
    $lines = $this->journalLines();

    $again = repairer()->repair();

    expect($again->repaired())->toBe(0)->and($again->examined)->toBe(1)->and($this->journalLines())->toBe($lines);
});

it('repairs a cancellation that did not reach the journal', function () {
    $result = LaravelDataErasure::table('users')->whereKey('5')->register();
    $path = $this->journalDir.'/erasure-log.jsonl';
    rename($path, $path.'.off');
    mkdir($path);
    LaravelDataErasure::cancel($result->record->id);
    rmdir($path);
    rename($path.'.off', $path);

    expect($this->journalLines())->toHaveCount(1);

    repairer()->repair();
    $last = array_values(array_filter($this->journalLines(), fn ($l) => $l['id'] === $result->record->id));

    expect(end($last)['deleted_at'])->not->toBeNull();
});

it('is due when a write was left degraded, and then runs on its own turn', function () {
    Cache::flush();
    repairer()->repair();

    expect(repairer()->due())->toBeFalse();

    Schema::rename('erasure_requests', 'erasure_requests_off');
    LaravelDataErasure::table('users')->whereKey('9')->effectiveAt(now()->addDay())->register();
    Schema::rename('erasure_requests_off', 'erasure_requests');

    expect(repairer()->due())->toBeTrue();

    $this->artisan('erasure:process')->expectsOutputToContain('Repaired 1 in the database')->assertExitCode(0);

    expect(ErasureRequest::query()->count())->toBe(1)->and(repairer()->due())->toBeFalse();
});

it('is due every five minutes as a safety net, and not before', function () {
    $now = CarbonImmutable::parse('2026-12-17 10:00:00', 'UTC');
    repairer()->repair($now);

    expect(repairer()->due($now->addSeconds(299)))->toBeFalse()
        ->and(repairer()->due($now->addSeconds(300)))->toBeTrue();
});

it('does nothing in a normal process run when it is not due', function () {
    repairer()->repair();

    $this->artisan('erasure:process')->doesntExpectOutputToContain('Repaired')->assertExitCode(0);
});

it('widens the window by itself after a long outage', function () {
    $id = registerWithDatabaseDown();
    $now = CarbonImmutable::now('UTC');
    // The last pass that finished well was three days ago: the registration is inside the window.
    Cache::put('laravel-data-erasure:repair:watermark', $now->subDays(3)->format('Y-m-d\TH:i:s\Z'), 600);

    expect(repairer()->repair($now)->database)->toBe(1)->and(ErasureRequest::query()->sole()->id)->toBe($id);
});

it('leaves out of the window what is older than the last good pass', function () {
    registerWithDatabaseDown();
    $now = CarbonImmutable::now('UTC')->addDays(2);
    Cache::put('laravel-data-erasure:repair:watermark', $now->subMinute()->format('Y-m-d\TH:i:s\Z'), 600);

    expect(repairer()->repair($now)->repaired())->toBe(0)->and(ErasureRequest::query()->count())->toBe(0);
});

it('keeps the window where it was when a pass does not finish well, so the next one goes on', function () {
    $now = CarbonImmutable::now('UTC');
    $mark = $now->subDays(1)->format('Y-m-d\TH:i:s\Z');
    Cache::put('laravel-data-erasure:repair:watermark', $mark, 600);
    registerWithDatabaseDown();
    Schema::rename('erasure_requests', 'erasure_requests_off');

    $failed = repairer()->repair($now);
    Schema::rename('erasure_requests_off', 'erasure_requests');

    expect($failed->complete())->toBeFalse()
        ->and(Cache::get('laravel-data-erasure:repair:watermark'))->toBe($mark)
        ->and(repairer()->due())->toBeTrue();

    expect(repairer()->repair($now)->complete())->toBeTrue()
        ->and(Cache::get('laravel-data-erasure:repair:watermark'))->not->toBe($mark);
});

it('stops at its limit of writes and finishes in the next pass', function () {
    Schema::rename('erasure_requests', 'erasure_requests_off');

    for ($i = 0; $i < Repairer::MAX_WRITES + 20; $i++) {
        LaravelDataErasure::table('users')->whereKey((string) $i)->register();
    }

    Schema::rename('erasure_requests_off', 'erasure_requests');

    $first = repairer()->repair();
    $second = repairer()->repair();

    expect($first->capped)->toBeTrue()->and($first->database)->toBe(Repairer::MAX_WRITES)
        ->and($second->database)->toBe(20)->and($second->complete())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(Repairer::MAX_WRITES + 20);
});

it('does not run while an import runs', function () {
    registerWithDatabaseDown();
    Cache::put(ImportLock::MARKER, true, 60);

    $result = repairer()->repair();

    expect($result->skipped)->toBeTrue()->and(ErasureRequest::query()->count())->toBe(0);
});

it('does nothing with the journal disabled', function () {
    config()->set('data-erasure.journal.enabled', false);

    expect(repairer()->repair()->skipped)->toBeTrue();
});

it('does not repair a request whose identity differs between the database and the journal', function () {
    $id = registerWithDatabaseDown();
    $path = $this->journalDir.'/erasure-log.jsonl';
    $line = json_decode(trim((string) file_get_contents($path)), true);
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->forceCreate(array_merge(
        ErasureRecord::fromArray($line)->toModelAttributes(),
        ['record_id' => '12345'],
    )));

    $result = repairer()->repair();

    expect($result->conflicts)->toBe(1)->and($result->failed)->toBe(0)->and($result->complete())->toBeTrue()
        ->and(ErasureRequest::withTrashed()->findOrFail($id)->record_id)->toBe('12345');
});

it('finds where the recent part of a journal starts, however big the file is', function () {
    $path = $this->journalDir.'/erasure-log.jsonl';
    mkdir($this->journalDir, 0775, true);
    $line = fn (string $when) => json_encode(array_merge(
        ErasureRecord::fromModel(
            ErasureRequest::factory()->create(['created_at' => $when, 'updated_at' => $when]),
        )->toArray(),
    ))."\n";

    $content = '';

    for ($i = 0; $i < 400; $i++) {
        $content .= $line('2026-01-01 00:00:00');
    }

    $recentStart = strlen($content);

    for ($i = 0; $i < 3; $i++) {
        $content .= $line('2026-12-01 00:00:00');
    }

    file_put_contents($path, $content);
    $reader = new JournalReader($path);
    $cut = CarbonImmutable::parse('2026-06-01', 'UTC');

    expect($reader->offsetOfRecent(fn ($r) => $r->updatedAt->lessThan($cut), 10_000))->toBe($recentStart)
        ->and(iterator_count($reader->lines(null, $recentStart)))->toBe(3);

    file_put_contents($path, $line('2026-12-01 00:00:00').$line('2026-12-02 00:00:00'));
    expect($reader->offsetOfRecent(fn ($r) => $r->updatedAt->lessThan($cut), 10_000))->toBe(0);

    file_put_contents($path, '');
    expect($reader->offsetOfRecent(fn ($r) => true))->toBe(0);
});

it('keeps a cancellation whose journal write failed: the database decides, and the repair completes the journal', function () {
    $result = LaravelDataErasure::table('users')->whereKey('3')->effectiveAt(now()->subMinute())->register();
    $id = $result->record->id;
    $path = $this->journalDir.'/erasure-log.jsonl';
    $saved = file_get_contents($path);
    unlink($path);
    mkdir($path);

    $cancel = LaravelDataErasure::cancel($id);

    rmdir($path);
    file_put_contents($path, $saved);

    expect($cancel->databasePersisted())->toBeTrue()->and($cancel->journalPersisted())->toBeFalse();

    $this->artisan('erasure:process')->assertExitCode(0);

    $row = ErasureRequest::withTrashed()->findOrFail($id);
    $lines = array_values(array_filter($this->journalLines(), fn ($l) => $l['id'] === $id && $l['deleted_at'] !== null));

    expect($row->deleted_at)->not->toBeNull()->and($row->executed_at)->toBeNull()
        ->and($lines)->toHaveCount(1);
})->group('INV-010');

it('executes anyway when the repair cannot finish, and fails so that it is noticed', function () {
    $result = LaravelDataErasure::table('users')->whereKey('3')->effectiveAt(now()->subMinute())->register();
    repairerNeeded();
    // A journal that cannot be written: the repair cannot finish, the execution can.
    $path = $this->journalDir.'/erasure-log.jsonl';
    $saved = file_get_contents($path);
    unlink($path);
    mkdir($path);

    $this->artisan('erasure:process')
        ->expectsOutputToContain('The repair did not finish')
        ->expectsOutputToContain('Examined 1')
        ->assertExitCode(1);

    rmdir($path);
    file_put_contents($path, $saved);

    expect($result->record->id)->not->toBeEmpty();
});

it('keeps an import hold alive as the import goes on', function () {
    $lock = app(ImportLock::class);
    $seen = null;

    $lock->run(function () use ($lock, &$seen): void {
        Cache::forget(ImportLock::MARKER);
        $lock->renew();
        $seen = $lock->held();
    });

    expect($seen)->toBeTrue()->and($lock->held())->toBeFalse();
    $lock->renew();
    expect($lock->held())->toBeFalse();
});

function repairerNeeded(): void
{
    repairer()->markNeeded();
}

it('still repairs a request that sits before an old-dated line at the end of the journal', function () {
    $id = registerWithDatabaseDown();
    $path = $this->journalDir.'/erasure-log.jsonl';
    $line = json_decode(trim((string) file_get_contents($path)), true);
    $old = array_merge($line, [
        'id' => strtolower((string) Str::ulid()),
        'created_at' => '2020-01-01T00:00:00Z',
        'updated_at' => '2020-01-01T00:00:00Z',
        'effective_at' => '2020-01-08T00:00:00Z',
        'record_id' => '4242',
    ]);
    file_put_contents($path, json_encode($old, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);

    $result = repairer()->repair();

    expect($result->database)->toBe(1)->and(ErasureRequest::query()->where('id', $id)->exists())->toBeTrue();
});

it('does not append to a journal it could not read, and the pass is not complete', function () {
    registerWithDatabaseDown();
    $path = $this->journalDir.'/erasure-log.jsonl';
    $lines = $this->journalLines();
    chmod($path, 0000);

    $result = repairer()->repair();
    chmod($path, 0644);

    expect($result->complete())->toBeFalse()->and($result->journal)->toBe(0)
        ->and($this->journalLines())->toBe($lines);
});

it('does not run two passes at once', function () {
    registerWithDatabaseDown();
    $lock = Cache::getStore()->lock('laravel-data-erasure:repair:running', 60);
    expect($lock->get())->toBeTrue();

    expect(repairer()->repair()->skipped)->toBeTrue()->and(ErasureRequest::query()->count())->toBe(0);

    $lock->release();
});

it('never goes further back than seven days, however long the repair has been failing', function () {
    $id = registerWithDatabaseDown();
    $now = CarbonImmutable::now('UTC')->addDays(9);
    Cache::put('laravel-data-erasure:repair:watermark', $now->subDays(8)->format('Y-m-d\TH:i:s\Z'), 600);

    expect(repairer()->repair($now)->database)->toBe(0)->and(ErasureRequest::query()->where('id', $id)->exists())->toBeFalse();
});
