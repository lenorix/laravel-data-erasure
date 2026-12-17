<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\Enums\BatchState;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureCancelled;
use Lenorix\LaravelDataErasure\Events\ErasureExecuted;
use Lenorix\LaravelDataErasure\Events\ErasureImported;
use Lenorix\LaravelDataErasure\Exceptions\BatchNotFoundException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelBatchException;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\InvalidConfigurationException;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Execution\StrategyResolver;
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;
use Lenorix\LaravelDataErasure\Journal\Compactor;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Recovery\Importer;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Lenorix\LaravelDataErasure\Recovery\Repairer;
use Lenorix\LaravelDataErasure\Registration\BatchBuilder;
use Lenorix\LaravelDataErasure\Registration\BatchResult;
use Lenorix\LaravelDataErasure\Registration\ErasureBuilder;
use Lenorix\LaravelDataErasure\Retention\Pruner;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Lenorix\LaravelDataErasure\Tests\Support\FakeStrategy;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

beforeEach(function () {
    FakeStrategy::reset();
    app()->singleton(StrategyResolver::class, fn ($app) => new StrategyResolver($app, ['custom' => FakeStrategy::class, 'delete' => FakeStrategy::class, 'redact' => FakeStrategy::class]));
});

/**
 * What a running import leaves in the cache. Returns what ends it.
 */
function simulateImportRunning(): Closure
{
    $lock = Cache::lock(ImportLock::KEY, 600);
    $lock->get();
    Cache::put(ImportLock::MARKER, true, 600);

    return function () use ($lock): void {
        Cache::forget(ImportLock::MARKER);
        $lock->release();
    };
}

/**
 * Three operations on three tables, effective at the given date.
 */
function registerBatch(string $effectiveAt = '-1 day'): BatchResult
{
    return LaravelDataErasure::batch()
        ->effectiveAt(CarbonImmutable::parse($effectiveAt, 'UTC'))
        ->add(fn ($e) => $e->table('orders')->whereKey(42, 'user_id')->delete())
        ->add(fn ($e) => $e->table('profiles')->whereKey(42, 'user_id')->redact(['bio' => null]))
        ->add(fn ($e) => $e->table('audits')->whereKey(42, 'user_id')->custom())
        ->register();
}

it('registers several operations as one batch that shares the group id and the effective date', function () {
    $result = registerBatch('2030-01-01');

    $rows = ErasureRequest::withTrashed()->orderBy('id')->get();

    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('group_id')->unique()->all())->toBe([$result->id])
        ->and($rows->map(fn ($r) => $r->effective_at->toIso8601ZuluString())->unique()->all())->toBe(['2030-01-01T00:00:00Z'])
        ->and($rows->pluck('container')->all())->toBe(['orders', 'profiles', 'audits'])
        ->and($rows->pluck('id')->all())->toBe($result->requestIds())
        ->and($result->degraded())->toBeFalse();
});

it('writes the whole batch to the journal in order, with the group id', function () {
    $result = registerBatch();

    $lines = $this->journalLines();

    expect($lines)->toHaveCount(3)
        ->and(array_column($lines, 'id'))->toBe($result->requestIds())
        ->and(array_unique(array_column($lines, 'group_id')))->toBe([$result->id]);
});

it('keeps a request that is not part of a batch without a group id', function () {
    $result = LaravelDataErasure::table('users')->whereKey(1)->register();

    expect($result->record->groupId)->toBeNull()
        ->and($this->journalLines()[0]['group_id'])->toBeNull();
});

it('accepts an operation that is already built', function () {
    $result = LaravelDataErasure::batch()
        ->add(LaravelDataErasure::table('orders')->whereKey(1, 'user_id')->delete())
        ->register();

    expect(ErasureRequest::query()->where('group_id', $result->id)->count())->toBe(1);
});

it('refuses an empty batch', function () {
    LaravelDataErasure::batch()->register();
})->throws(InvalidErasureRecordException::class);

it('refuses to register or schedule an operation of a batch on its own', function () {
    LaravelDataErasure::batch()->add(function ($e) {
        $operation = $e->table('orders')->whereKey(1, 'user_id')->delete();

        expect(fn () => $operation->register())->toThrow(InvalidErasureRecordException::class)
            ->and(fn () => $operation->effectiveAt('2030-01-01'))->toThrow(InvalidErasureRecordException::class);

        return $operation;
    });
});

it('refuses an operation that already has its own effective date', function () {
    LaravelDataErasure::batch()->add(LaravelDataErasure::table('orders')->whereKey(1, 'user_id')->delete()->effectiveAt('2030-01-01'));
})->throws(InvalidErasureRecordException::class);

it('creates the operations of a batch with increasing ids', function () {
    $ids = collect(range(1, 50))
        ->reduce(fn (BatchBuilder $batch, int $i) => $batch->add(fn ($e) => $e->table('t')->whereKey($i, 'user_id')->delete()), LaravelDataErasure::batch())
        ->register()
        ->requestIds();

    $sorted = $ids;
    sort($sorted);

    expect($ids)->toBe($sorted);
});

it('reports the progress of a batch as executed of total', function () {
    $result = registerBatch();
    $batch = LaravelDataErasure::batch($result->id);

    $before = $batch->status();

    expect($before->state)->toBe(BatchState::NotStarted)
        ->and($before->progress())->toBe('0/3')
        ->and($before->pending)->toBe(3);

    FakeStrategy::$failing[$result->requestIds()[1]] = true;
    app(Executor::class)->process();

    $partial = $batch->status();

    expect($partial->state)->toBe(BatchState::Partial)
        ->and($partial->progress())->toBe('1/3')
        ->and($partial->pending)->toBe(2)
        ->and($partial->isComplete())->toBeFalse();

    FakeStrategy::$failing = [];
    app(Executor::class)->process();

    expect($batch->status()->state)->toBe(BatchState::Complete)
        ->and($batch->status()->progress())->toBe('3/3')
        ->and($batch->status()->isComplete())->toBeTrue();
});

it('executes the operations in id order', function () {
    $result = registerBatch();

    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toBe($result->requestIds())
        ->and($summary->executed)->toBe(3)
        ->and($summary->waiting)->toBe(0);
});

it('does not run an operation while an earlier one of its batch is not executed', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    FakeStrategy::$failing[$ids[0]] = true;

    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$ids[0]])
        ->and($summary->failed)->toBe(1)
        ->and($summary->executed)->toBe(0)
        ->and($summary->waiting)->toBe(2)
        ->and($summary->warnings)->toHaveCount(1)
        ->and($summary->warnings[0])->toContain($ids[0])->toContain($result->id)
        ->and($summary->hasErrors())->toBeTrue();
})->group('INV-096');

it('lets the operations before the failed one run and holds the ones after it', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    FakeStrategy::$failing[$ids[1]] = true;

    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$ids[0], $ids[1]])
        ->and($summary->executed)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and($summary->waiting)->toBe(1);
})->group('INV-096');

it('tries the failed operation first on the next run and then the ones that waited', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    FakeStrategy::$failing[$ids[1]] = true;
    app(Executor::class)->process();

    FakeStrategy::$failing = [];
    FakeStrategy::$calls = [];
    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$ids[1], $ids[2]])
        ->and($summary->executed)->toBe(2)
        ->and($summary->waiting)->toBe(0)
        ->and(LaravelDataErasure::batch($result->id)->status()->isComplete())->toBeTrue();
})->group('INV-096');

it('holds back a batch while another process works on an earlier operation of it', function () {
    app()->singleton(RequestLock::class, fn ($app) => new RequestLock($app->make('cache'), 0));
    app()->forgetInstance(Executor::class);
    $result = registerBatch();
    $ids = $result->requestIds();
    $held = Cache::getStore()->lock('laravel-data-erasure:request:'.$ids[0], 30);
    $held->get();

    try {
        $summary = app(Executor::class)->process();
    } finally {
        $held->release();
    }

    expect($summary->locked)->toBe(1)
        ->and($summary->waiting)->toBe(2)
        ->and($summary->executed)->toBe(0)
        ->and(FakeStrategy::$calls)->toBe([]);
})->group('INV-096');

it('does not hold back a batch whose earlier operation another process has just executed', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    $done = false;
    // Another process finishes the first operation after this run has listed it.
    Event::listen('eloquent.retrieved: '.ErasureRequest::class, function (ErasureRequest $row) use ($ids, &$done): void {
        if (! $done && $row->id === $ids[0]) {
            $done = true;
            DB::table('erasure_requests')->where('id', $ids[0])->update(['executed_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]);
        }
    });

    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$ids[1], $ids[2]])
        ->and($summary->executed)->toBe(2)
        ->and($summary->waiting)->toBe(0);
});

it('does not hold back requests that are not in a batch', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    FakeStrategy::$failing[$ids[0]] = true;
    $alone = LaravelDataErasure::table('other')->whereKey(1)->effectiveAt(CarbonImmutable::parse('-1 day', 'UTC'))->custom()->register();

    $summary = app(Executor::class)->process();

    expect(array_column(FakeStrategy::$calls, 0))->toContain($alone->record->id)
        ->and($summary->executed)->toBe(1)
        ->and($summary->waiting)->toBe(2);
});

it('holds back the rest of a batch in a replay when one operation fails', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    app(Executor::class)->process();
    FakeStrategy::$calls = [];
    FakeStrategy::$failing[$ids[1]] = true;

    $summary = app(Executor::class)->replay();

    expect(array_column(FakeStrategy::$calls, 0))->toBe([$ids[0], $ids[1]])
        ->and($summary->failed)->toBe(1)
        ->and($summary->waiting)->toBe(1);
})->group('INV-096');

it('does not know a batch that does not exist', function () {
    LaravelDataErasure::batch('01j9zk3m4n5p6q7r8s9t0v1w2x')->status();
})->throws(BatchNotFoundException::class);

it('cancels the whole batch before the safety margin and never executes it', function () {
    Event::fake([ErasureCancelled::class]);
    $result = registerBatch('+1 hour');

    $cancelled = LaravelDataErasure::batch($result->id)->cancel();

    expect($cancelled->results)->toHaveCount(3)
        ->and(ErasureRequest::withTrashed()->where('group_id', $result->id)->whereNotNull('deleted_at')->count())->toBe(3)
        ->and(LaravelDataErasure::batch($result->id)->status()->state)->toBe(BatchState::Cancelled)
        ->and($this->journalLines())->toHaveCount(6)
        ->and(array_column(array_slice($this->journalLines(), 3), 'id'))->toBe($result->requestIds());

    Event::assertDispatchedTimes(ErasureCancelled::class, 3);

    app(Executor::class)->process(CarbonImmutable::now('UTC')->addDay());

    expect(FakeStrategy::$calls)->toBe([]);
});

it('cancels a batch again without writing anything', function () {
    $result = registerBatch('+1 hour');
    LaravelDataErasure::batch($result->id)->cancel();
    $lines = count($this->journalLines());

    LaravelDataErasure::batch($result->id)->cancel();

    expect($this->journalLines())->toHaveCount($lines);
});

it('refuses to cancel a batch from the safety margin before its effective date', function () {
    $result = registerBatch('+3 seconds');

    LaravelDataErasure::batch($result->id)->cancel();
})->throws(CannotCancelBatchException::class);

it('uses the configured safety margin', function () {
    config()->set('data-erasure.batches.cancel_margin_seconds', 3600);
    $result = registerBatch('+30 minutes');

    expect(fn () => LaravelDataErasure::batch($result->id)->cancel())->toThrow(CannotCancelBatchException::class);

    config()->set('data-erasure.batches.cancel_margin_seconds', 0);

    LaravelDataErasure::batch($result->id)->cancel();

    expect(LaravelDataErasure::batch($result->id)->status()->isCancelled())->toBeTrue();
});

it('refuses to cancel a batch that already started to run, leaving all of it untouched', function () {
    $result = registerBatch('+1 hour');
    $first = ErasureRequest::query()->findOrFail($result->requestIds()[0]);
    ErasureRequest::withinPackageOperation(fn () => $first->forceFill(['executed_at' => now()])->save());

    expect(fn () => LaravelDataErasure::batch($result->id)->cancel())->toThrow(CannotCancelBatchException::class)
        ->and(ErasureRequest::withTrashed()->where('group_id', $result->id)->whereNotNull('deleted_at')->count())->toBe(0);
});

it('does not cancel a batch that does not exist', function () {
    LaravelDataErasure::batch('01j9zk3m4n5p6q7r8s9t0v1w2x')->cancel();
})->throws(BatchNotFoundException::class);

it('does not let one request of a batch be cancelled on its own', function () {
    $result = registerBatch('+1 hour');
    $id = $result->requestIds()[0];

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(ForbiddenOperationException::class)
        ->and(fn () => ErasureRequest::query()->findOrFail($id)->delete())->toThrow(ForbiddenOperationException::class)
        ->and(ErasureRequest::withTrashed()->where('group_id', $result->id)->whereNotNull('deleted_at')->count())->toBe(0);
});

it('treats a batch left half cancelled as cancelled: it is not executed and the cancellation can be finished', function () {
    $result = registerBatch('-1 minute');
    $first = ErasureRequest::query()->findOrFail($result->requestIds()[0]);
    $first->cancelAt(CarbonImmutable::now('UTC')->setMicrosecond(0));

    $summary = app(Executor::class)->process();

    expect($summary->executed)->toBe(0)
        ->and(FakeStrategy::$calls)->toBe([]);

    LaravelDataErasure::batch($result->id)->cancel();

    expect(LaravelDataErasure::batch($result->id)->status()->cancelled)->toBe(3);
});

it('is not executed again in a replay once it is cancelled', function () {
    $result = registerBatch('+1 hour');
    LaravelDataErasure::batch($result->id)->cancel();

    app(Executor::class)->replay(null, null, CarbonImmutable::now('UTC')->addDay());

    expect(FakeStrategy::$calls)->toBe([]);
});

it('keeps the group id when the requests are imported from the journal', function () {
    $result = registerBatch();
    $path = $this->journalDir.'/copy.jsonl';
    copy($this->journalDir.'/erasure-log.jsonl', $path);
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->forceDelete());

    app(Importer::class)->import([$path]);

    expect(ErasureRequest::query()->where('group_id', $result->id)->count())->toBe(3);
});

it('does not merge two representations with a different group id', function () {
    $a = LaravelDataErasure::table('users')->whereKey(1)->toRecord();
    $other = ErasureRecord::fromArray(array_merge($a->toArray(), ['group_id' => '01j9zk3m4n5p6q7r8s9t0v1w2x']));

    $result = (new Reconciler)->merge($a, $other);

    expect($result->hasConflict())->toBeTrue()
        ->and($result->conflictingFields)->toBe(['group_id']);
});

it('reads a journal line written before batches existed', function () {
    $line = LaravelDataErasure::table('users')->whereKey(1)->toRecord()->toArray();
    unset($line['group_id']);

    expect(ErasureRecord::fromArray($line)->groupId)->toBeNull();
});

it('rejects a group id that is not a ULID', function () {
    $line = LaravelDataErasure::table('users')->whereKey(1)->toRecord()->toArray();

    ErasureRecord::fromArray(array_merge($line, ['group_id' => 'not-a-ulid']));
})->throws(InvalidErasureRecordException::class);

it('validates the cancellation margin of batches', function () {
    config()->set('data-erasure.batches.cancel_margin_seconds', -1);

    app(ErasureConfig::class)->batchCancelMarginSeconds();
})->throws(InvalidConfigurationException::class);

it('prunes a batch only when every one of its requests is expired', function () {
    $result = registerBatch('2000-01-01');
    $ids = $result->requestIds();

    ErasureRequest::withinPackageOperation(function () use ($ids) {
        foreach ([$ids[0], $ids[1]] as $id) {
            ErasureRequest::query()->findOrFail($id)->forceFill(['executed_at' => '2000-01-02 00:00:00'])->save();
        }
    });

    $first = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($first->deleted)->toBe(0)
        ->and(ErasureRequest::query()->where('group_id', $result->id)->count())->toBe(3)
        ->and($this->journalLines())->toHaveCount(3);

    ErasureRequest::withinPackageOperation(
        fn () => ErasureRequest::query()->findOrFail($ids[2])->forceFill(['executed_at' => '2000-01-02 00:00:00'])->save(),
    );

    $second = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($second->deleted)->toBe(3)
        ->and(ErasureRequest::withTrashed()->count())->toBe(0);
});

it('has a builder that can only be created through the facade', function () {
    expect(LaravelDataErasure::table('orders'))->toBeInstanceOf(ErasureBuilder::class);
});

it('reports in a dry run exactly what a real prune removes, batches included', function () {
    $result = registerBatch('2000-01-01');
    $ids = $result->requestIds();

    // One request of the batch is still pending, so the whole batch stays; a lone old request goes.
    ErasureRequest::withinPackageOperation(function () use ($ids) {
        foreach ([$ids[0], $ids[1]] as $id) {
            ErasureRequest::query()->findOrFail($id)->forceFill(['executed_at' => '2000-01-02 00:00:00'])->save();
        }
    });
    $lone = LaravelDataErasure::table('users')->whereKey(7)->effectiveAt('2000-01-01')->register()->record->id;
    ErasureRequest::withinPackageOperation(
        fn () => ErasureRequest::query()->findOrFail($lone)->forceFill(['executed_at' => '2000-01-02 00:00:00'])->save(),
    );

    $now = CarbonImmutable::parse('2026-12-20', 'UTC');
    $journal = file_get_contents($this->journalDir.'/erasure-log.jsonl');

    $dry = app(Pruner::class)->prune(true, $now);

    expect(file_get_contents($this->journalDir.'/erasure-log.jsonl'))->toBe($journal)
        ->and(ErasureRequest::withTrashed()->count())->toBe(4);

    $real = app(Pruner::class)->prune(false, $now);

    expect($dry->deleted)->toBe($real->deleted)->toBe(1)
        ->and($dry->journalRemoved)->toBe($real->journalRemoved)
        ->and($dry->journalsCompacted)->toBe($real->journalsCompacted)
        ->and($dry->hasErrors())->toBeFalse();
});

it('makes a request effective after the configured delay when no date is given', function () {
    config()->set('data-erasure.defaults.effective_delay_days', 7);
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00', 'UTC'));

    $single = LaravelDataErasure::table('users')->whereKey(1)->register()->record;
    $batch = LaravelDataErasure::batch()->add(fn ($e) => $e->table('orders')->whereKey(1, 'user_id')->delete())->register();

    expect($single->effectiveAt->toIso8601ZuluString())->toBe('2026-12-24T10:00:00Z')
        ->and($batch->results[0]->record->effectiveAt->toIso8601ZuluString())->toBe('2026-12-24T10:00:00Z');

    app(Executor::class)->process();

    expect(FakeStrategy::$calls)->toBe([]);
});

it('keeps an explicit effective date over the default delay', function () {
    config()->set('data-erasure.defaults.effective_delay_days', 7);

    $record = LaravelDataErasure::table('users')->whereKey(1)->effectiveAt('2030-01-01')->register()->record;

    expect($record->effectiveAt->toIso8601ZuluString())->toBe('2030-01-01T00:00:00Z');
});

it('validates the default delay', function () {
    config()->set('data-erasure.defaults.effective_delay_days', -1);

    app(ErasureConfig::class)->defaultEffectiveDelayDays();
})->throws(InvalidConfigurationException::class);

/**
 * Three requests of one old batch; $states gives the executed date (or null = pending) of each.
 *
 * @param  array{0: ?string, 1: ?string, 2: ?string}  $states
 * @return list<ErasureRecord>
 */
function oldBatch(string $journalPath, array $states, bool $rowsInDatabase = true): array
{
    $result = registerBatch('2000-01-01');
    $records = [];

    foreach ($result->requestIds() as $index => $id) {
        $row = ErasureRequest::query()->findOrFail($id);

        if ($states[$index] !== null) {
            ErasureRequest::withinPackageOperation(fn () => $row->forceFill(['executed_at' => $states[$index]])->save());
        }

        $records[] = ErasureRecord::fromModel($row->fresh());
    }

    return $records;
}

it('keeps a whole batch when a sibling is pending only in the journal', function () {
    $records = oldBatch($this->journalDir, ['2000-01-02 00:00:00', '2000-01-02 00:00:00', null]);
    // The third request lost its row (an old backup): the journal still says it is pending.
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->whereKey($records[2]->id)->forceDelete());
    // And the journal knows the first two as executed.
    writeSource($this->journalDir.'/erasure-log.jsonl', [
        withState($records[0], '2000-01-02', null),
        withState($records[1], '2000-01-02', null),
        $records[2],
    ]);
    $now = CarbonImmutable::parse('2026-12-20', 'UTC');

    $dry = app(Pruner::class)->prune(true, $now);
    $real = app(Pruner::class)->prune(false, $now);

    expect($dry->deleted)->toBe(0)->and($dry->journalRemoved)->toBe(0)
        ->and($real->deleted)->toBe(0)->and($real->journalRemoved)->toBe(0)
        ->and(ErasureRequest::query()->count())->toBe(2)
        ->and($this->journalLines())->toHaveCount(3);
});

it('keeps a whole batch when the journal knows a later execution of one sibling', function () {
    $records = oldBatch($this->journalDir, ['2000-01-02 00:00:00', '2000-01-02 00:00:00', '2000-01-02 00:00:00']);
    writeSource($this->journalDir.'/erasure-log.jsonl', [
        withState($records[0], '2000-01-02', null),
        withState($records[1], '2000-01-02', null),
        withState($records[2], '2026-06-01', null),
    ]);

    $real = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($real->deleted)->toBe(0)->and($real->journalRemoved)->toBe(0)
        ->and(ErasureRequest::query()->count())->toBe(3)
        ->and($this->journalLines())->toHaveCount(3);
});

it('keeps a whole batch when a sibling is pending in the database, though its rows have no journal line', function () {
    oldBatch($this->journalDir, ['2000-01-02 00:00:00', '2000-01-02 00:00:00', null]);
    unlink($this->journalDir.'/erasure-log.jsonl');

    $real = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));

    expect($real->deleted)->toBe(0)->and(ErasureRequest::query()->count())->toBe(3);
});

it('removes a batch whose every request is expired, from the database and the journal', function () {
    $records = oldBatch($this->journalDir, ['2000-01-02 00:00:00', '2000-01-02 00:00:00', '2000-01-02 00:00:00']);
    $now = CarbonImmutable::parse('2026-12-20', 'UTC');

    $dry = app(Pruner::class)->prune(true, $now);
    $real = app(Pruner::class)->prune(false, $now);

    expect($dry->deleted)->toBe(3)->and($real->deleted)->toBe(3)
        ->and($dry->journalRemoved)->toBe($real->journalRemoved)
        ->and(ErasureRequest::withTrashed()->count())->toBe(0)
        ->and(count($records))->toBe(3);
});

it('does not remove a request one day early around 29 February', function () {
    config()->set('data-erasure.retention.years', 1);
    $row = ErasureRequest::factory()->create(['executed_at' => '2027-03-01 00:00:00', 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-03-01 00:00:00']);

    $early = app(Pruner::class)->prune(false, CarbonImmutable::parse('2028-02-29 00:00:00', 'UTC'));

    expect($early->deleted)->toBe(0)->and(ErasureRequest::query()->whereKey($row->id)->exists())->toBeTrue();

    $due = app(Pruner::class)->prune(false, CarbonImmutable::parse('2028-03-01 00:00:00', 'UTC'));

    expect($due->deleted)->toBe(1);
});

it('keeps the journal and the database consistent when a listener throws after a cancellation', function () {
    $result = registerBatch('+1 hour');
    Event::listen(ErasureCancelled::class, fn () => throw new RuntimeException('listener failed'));

    expect(fn () => LaravelDataErasure::batch($result->id)->cancel())->toThrow(RuntimeException::class);

    expect(ErasureRequest::withTrashed()->where('group_id', $result->id)->whereNotNull('deleted_at')->count())->toBe(3)
        ->and(array_filter(array_column($this->journalLines(), 'deleted_at')))->toHaveCount(3);

    app(Executor::class)->process(CarbonImmutable::now('UTC')->addDay());

    expect(FakeStrategy::$calls)->toBe([]);
});

it('keeps the journal and the database consistent when a listener throws after a single cancellation', function () {
    $id = LaravelDataErasure::table('users')->whereKey(1)->register()->record->id;
    Event::listen(ErasureCancelled::class, fn () => throw new RuntimeException('listener failed'));

    expect(fn () => LaravelDataErasure::cancel($id))->toThrow(RuntimeException::class)
        ->and(ErasureRequest::withTrashed()->findOrFail($id)->trashed())->toBeTrue();
});

it('does not let a request be added to a batch that already exists', function () {
    $result = registerBatch();

    expect(fn () => ErasureRequest::factory()->create(['group_id' => $result->id]))->toThrow(ForbiddenOperationException::class)
        ->and(ErasureRequest::withTrashed()->where('group_id', $result->id)->count())->toBe(3);
});

it('refuses to register the same batch builder twice', function () {
    $builder = LaravelDataErasure::batch()->add(fn ($e) => $e->table('orders')->whereKey(1, 'user_id')->delete());
    $builder->register();

    $builder->register();
})->throws(InvalidErasureRecordException::class);

it('reports a batch as cancelled even when some request of it had already run', function () {
    $result = registerBatch();
    $ids = $result->requestIds();
    ErasureRequest::withinPackageOperation(function () use ($ids) {
        ErasureRequest::query()->findOrFail($ids[0])->forceFill(['executed_at' => now()])->save();
        ErasureRequest::query()->findOrFail($ids[1])->cancelAt(CarbonImmutable::now('UTC'));
    });

    $status = LaravelDataErasure::batch($result->id)->status();

    expect($status->state)->toBe(BatchState::Cancelled)
        ->and($status->executed)->toBe(1)
        ->and($status->cancelled)->toBe(1)
        ->and($status->pending)->toBe(1);
});

it('writes nothing to the journal when the application rolls back its own transaction', function () {
    DB::beginTransaction();
    $single = LaravelDataErasure::table('users')->whereKey(1)->register();
    $batch = registerBatch('+1 hour');
    expect($single->journalDeferred)->toBeTrue()
        ->and($batch->results[0]->journalDeferred)->toBeTrue()
        ->and($this->journalLines())->toBe([]);
    DB::rollBack();

    expect($this->journalLines())->toBe([])
        ->and(ErasureRequest::withTrashed()->count())->toBe(0);
});

it('writes the journal when the application commits its own transaction', function () {
    DB::beginTransaction();
    $batch = registerBatch('+1 hour');
    LaravelDataErasure::table('users')->whereKey(1)->register();
    DB::commit();

    expect($this->journalLines())->toHaveCount(4)
        ->and(array_column(array_slice($this->journalLines(), 0, 3), 'id'))->toBe($batch->requestIds());
});

it('does not cancel in the journal what the application rolled back', function () {
    $single = LaravelDataErasure::table('users')->whereKey(1)->register()->record->id;
    $batch = registerBatch('+1 hour');
    $before = $this->journalLines();

    DB::beginTransaction();
    LaravelDataErasure::cancel($single);
    LaravelDataErasure::batch($batch->id)->cancel();
    expect($this->journalLines())->toBe($before);
    DB::rollBack();

    expect($this->journalLines())->toBe($before)
        ->and(ErasureRequest::withTrashed()->whereNotNull('deleted_at')->count())->toBe(0);

    DB::beginTransaction();
    LaravelDataErasure::cancel($single);
    LaravelDataErasure::batch($batch->id)->cancel();
    DB::commit();

    expect($this->journalLines())->toHaveCount(count($before) + 4)
        ->and(ErasureRequest::withTrashed()->whereNotNull('deleted_at')->count())->toBe(4);
});

it('pauses execution, replay and pruning while an import runs, and resumes afterwards', function () {
    registerBatch();
    $import = simulateImportRunning();

    $processed = app(Executor::class)->process();
    $replayed = app(Executor::class)->replay();
    $pruned = app(Pruner::class)->prune();

    expect($processed->paused)->toBeTrue()->and($processed->examined)->toBe(0)
        ->and($replayed->paused)->toBeTrue()
        ->and($pruned->paused)->toBeTrue()
        ->and(FakeStrategy::$calls)->toBe([]);

    $this->artisan('erasure:process')->expectsOutputToContain('An import is running')->assertExitCode(0);
    $this->artisan('erasure:prune')->expectsOutputToContain('An import is running')->assertExitCode(0);

    $import();

    expect(app(Executor::class)->process()->executed)->toBe(3);
});

it('holds the import lock during an import and releases it afterwards, even when it fails', function () {
    $seen = null;
    Event::listen(ErasureImported::class, function () use (&$seen) {
        $seen = app(ImportLock::class)->held();
    });
    registerBatch();
    $path = $this->journalDir.'/copy.jsonl';
    copy($this->journalDir.'/erasure-log.jsonl', $path);
    ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->forceDelete());

    app(Importer::class)->import([$path]);

    expect($seen)->toBeTrue()
        ->and(app(ImportLock::class)->held())->toBeFalse();

    expect(fn () => app(Importer::class)->import([$this->journalDir.'/missing.jsonl']))->toThrow(JournalException::class)
        ->and(app(ImportLock::class)->held())->toBeFalse();
});

it('refuses a second import while one is running', function () {
    $lock = Cache::lock(ImportLock::KEY, 60);
    $lock->get();

    expect(fn () => app(Importer::class)->import([$this->journalDir.'/whatever.jsonl']))->toThrow(ConcurrencyException::class);

    $lock->release();
});

it('prunes many requests with a number of queries that does not grow with each one', function () {
    config()->set('data-erasure.retention.years', 1);
    $gen = new RandomRecords(7);
    $records = [];

    for ($i = 0; $i < 1200; $i++) {
        $records[] = withState($gen->record(), '2000-01-02', null, '2000-01-01', '2000-01-02');
    }

    foreach (array_chunk($records, 200) as $chunk) {
        ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->insert(array_map(
            fn (ErasureRecord $r): array => array_merge($r->toModelAttributes(), ['strategy' => $r->strategy->value, 'payload' => $r->payload === null ? null : json_encode($r->payload), 'effective_at' => $r->effectiveAt, 'executed_at' => $r->executedAt, 'created_at' => $r->createdAt, 'updated_at' => $r->updatedAt, 'deleted_at' => $r->deletedAt]),
            $chunk,
        )));
    }

    writeSource($this->journalDir.'/erasure-log.jsonl', $records);

    DB::enableQueryLog();
    $result = app(Pruner::class)->prune(false, CarbonImmutable::parse('2026-12-20', 'UTC'));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($result->deleted)->toBe(1200)
        ->and($result->journalRemoved)->toBe(1200)
        ->and($queries)->toBeLessThan(60)
        ->and(ErasureRequest::withTrashed()->count())->toBe(0);
});

it('releases the import lock left by a killed import with erasure:import-unlock', function () {
    $this->artisan('erasure:import-unlock')->expectsOutputToContain('nothing to release')->assertExitCode(0);

    simulateImportRunning();
    expect(app(ImportLock::class)->held())->toBeTrue();

    $this->artisan('erasure:import-unlock')->expectsConfirmation('The import lock is held. Release it only if the import was killed, not if it is still running. Release it?', 'no')->assertExitCode(1);
    expect(app(ImportLock::class)->held())->toBeTrue();

    $this->artisan('erasure:import-unlock --force')->expectsOutputToContain('released')->assertExitCode(0);
    expect(app(ImportLock::class)->held())->toBeFalse();
});

it('rolls a batch cancellation back and writes nothing when the database fails inside a transaction of the application', function () {
    $result = registerBatch('+1 day');
    $second = $result->requestIds()[1];
    DB::statement("CREATE TRIGGER block_update BEFORE UPDATE ON erasure_requests WHEN NEW.id = '{$second}' BEGIN SELECT RAISE(ABORT, 'boom'); END");
    $before = $this->journalLines();

    DB::beginTransaction();
    expect(fn () => LaravelDataErasure::batch($result->id)->cancel())->toThrow(QueryException::class);
    DB::commit();

    expect($this->journalLines())->toBe($before)
        ->and(ErasureRequest::withTrashed()->whereNotNull('deleted_at')->count())->toBe(0);
});

it('rolls a batch cancellation back and writes nothing when the database fails without a transaction of the application', function () {
    $result = registerBatch('+1 day');
    $second = $result->requestIds()[1];
    DB::statement("CREATE TRIGGER block_update BEFORE UPDATE ON erasure_requests WHEN NEW.id = '{$second}' BEGIN SELECT RAISE(ABORT, 'boom'); END");
    $before = $this->journalLines();

    expect(fn () => LaravelDataErasure::batch($result->id)->cancel())->toThrow(QueryException::class)
        ->and($this->journalLines())->toBe($before)
        ->and(ErasureRequest::withTrashed()->whereNotNull('deleted_at')->count())->toBe(0);
});

it('keeps a batch cancelled in the database when the journal fails, and the repair completes it', function () {
    $result = registerBatch('+1 day');
    $path = $this->journalDir.'/erasure-log.jsonl';
    $saved = file_get_contents($path);
    unlink($path);
    mkdir($path);

    $cancelled = LaravelDataErasure::batch($result->id)->cancel();

    rmdir($path);
    file_put_contents($path, $saved);

    expect($cancelled->degraded())->toBeTrue()
        ->and(ErasureRequest::withTrashed()->whereNotNull('deleted_at')->count())->toBe(3);

    $repair = app(Repairer::class)->repair();

    expect($repair->journal)->toBe(3)
        ->and(array_values(array_filter($this->journalLines(), fn ($l) => $l['deleted_at'] !== null)))->toHaveCount(3);
});

it('stops executing when an import starts in the middle of a run', function () {
    registerBatch();
    Event::listen(ErasureExecuted::class, fn () => Cache::put(ImportLock::MARKER, true, 60));

    $summary = app(Executor::class)->process();

    expect($summary->paused)->toBeTrue()
        ->and($summary->executed)->toBe(1)
        ->and(count(FakeStrategy::$calls))->toBe(1);
});

it('asks whether an import runs without taking its lock', function () {
    $lock = Cache::lock(ImportLock::KEY, 60);

    expect(app(ImportLock::class)->held())->toBeFalse()
        ->and($lock->get())->toBeTrue();

    $lock->release();
});

it('fails clearly when an import is started while another runs', function () {
    $import = simulateImportRunning();

    $this->artisan('erasure:import', ['files' => [$this->journalDir.'/x.jsonl']])->expectsOutputToContain('Another import is running')->assertExitCode(1);

    $import();
});

it('makes replay fail, not succeed, when an import pauses it', function () {
    $import = simulateImportRunning();

    $this->artisan('erasure:replay')->expectsOutputToContain('Run it again when the import has finished')->assertExitCode(1);

    $import();
});

it('keeps every batch whole when they are many and spread over small journal buckets', function () {
    config()->set('data-erasure.retention.years', 1);
    $gen = new RandomRecords(11);
    $records = [];
    $pending = [];

    for ($g = 0; $g < 600; $g++) {
        $groupId = strtolower((string) Str::ulid());

        for ($i = 0; $i < 2; $i++) {
            $base = $gen->record();
            $isPending = $g % 6 === 0 && $i === 1;
            $record = ErasureRecord::make(
                id: strtolower((string) Str::ulid()),
                connection: 'testing',
                container: 'orders',
                model: null,
                recordId: (string) ($g * 10 + $i),
                strategy: ErasureStrategy::Custom,
                payload: null,
                effectiveAt: at('2000-01-01'),
                executedAt: $isPending ? null : at('2000-01-02'),
                createdAt: at('2000-01-01'),
                updatedAt: at('2000-01-02'),
                deletedAt: null,
                groupId: $groupId,
            );
            $records[] = $record;
            $pending[$groupId] = ($pending[$groupId] ?? false) || $isPending;
        }
    }

    foreach (array_chunk($records, 200) as $chunk) {
        ErasureRequest::withinPackageOperation(fn () => ErasureRequest::query()->insert(array_map(
            fn (ErasureRecord $r): array => array_merge($r->toModelAttributes(), ['strategy' => $r->strategy->value, 'payload' => null]),
            $chunk,
        )));
    }

    writeSource($this->journalDir.'/erasure-log.jsonl', $records);

    $pruner = new Pruner(
        app(RetentionPolicy::class),
        app(Journal::class),
        new Compactor(new Reconciler, 3000),
        app(ErasureConfig::class),
        app('events'),
        new Reconciler,
        app(ImportLock::class),
    );
    $now = CarbonImmutable::parse('2026-12-20', 'UTC');

    $dry = $pruner->prune(true, $now);
    $real = $pruner->prune(false, $now);

    $keptGroups = count(array_filter($pending));
    $kept = $keptGroups * 2;

    expect($dry->deleted)->toBe($real->deleted)->toBe(1200 - $kept)
        ->and($dry->journalRemoved)->toBe($real->journalRemoved)->toBe(1200 - $kept)
        ->and(ErasureRequest::withTrashed()->count())->toBe($kept)
        ->and($this->journalLines())->toHaveCount($kept);

    foreach (ErasureRequest::withTrashed()->get()->groupBy('group_id') as $rows) {
        expect($rows)->toHaveCount(2);
    }
});
