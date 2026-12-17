<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Lenorix\LaravelDataErasure\Enums\ConflictType;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureConflictDetected;
use Lenorix\LaravelDataErasure\Events\ErasureImported;
use Lenorix\LaravelDataErasure\Events\ErasureRequested;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;
use Lenorix\LaravelDataErasure\Recovery\Importer;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function importer(int $bucketBytes = Importer::BUCKET_BYTES): Importer
{
    return new Importer(
        app(Journal::class),
        app(Reconciler::class),
        app(RetentionPolicy::class),
        app('events'),
        app(RequestLock::class),
        app(ImportLock::class),
        app('config'),
        $bucketBytes,
    );
}

function pending(int $seed): ErasureRecord
{
    $record = (new RandomRecords($seed))->record();

    return $record->withState(null, null, at('2026-01-01'), at('2026-01-01'));
}

beforeEach(function () {
    $this->source = $this->journalDir.'/sources/a.jsonl';
    $this->other = $this->journalDir.'/sources/b.jsonl';
    $this->current = $this->journalDir.'/erasure-log.jsonl';
});

it('inserts new requests, reports the metrics and incorporates them into the journal', function () {
    Event::fake([ErasureImported::class]);
    $a = pending(1);
    $b = withState(pending(2), executed: '2026-06-01');
    writeSource($this->source, [$a, $b]);

    $result = importer()->import([$this->source]);

    expect($result->read)->toBe(2)
        ->and($result->inserted)->toBe(2)
        ->and($result->merged + $result->unchanged + $result->conflicts + $result->invalid + $result->failed + $result->expired)->toBe(0)
        ->and($result->hasErrors())->toBeFalse()
        ->and($result->changedAnything())->toBeTrue()
        ->and(dbState())->toHaveCount(2)
        ->and(ErasureRecord::fromModel(ErasureRequest::withTrashed()->findOrFail($b->id))->equals($b))->toBeTrue()
        ->and(lineCount($this->current))->toBe(2);

    Event::assertDispatchedTimes(ErasureImported::class, 2);
})->group('INV-007', 'INV-075');

it('does not create duplicates nor redundant writes when importing the same content again', function () {
    writeSource($this->source, [pending(1), pending(2)]);
    importer()->import([$this->source]);
    $state = dbState();
    $lines = lineCount($this->current);

    $again = importer()->import([$this->source]);

    expect($again->unchanged)->toBe(2)
        ->and($again->inserted + $again->merged)->toBe(0)
        ->and($again->changedAnything())->toBeFalse()
        ->and(dbState())->toBe($state)
        ->and(lineCount($this->current))->toBe($lines);
})->group('INV-002', 'INV-008');

it('never deletes requests that are not in the sources', function () {
    $kept = ErasureRequest::factory()->create();
    writeSource($this->source, [pending(1)]);

    importer()->import([$this->source]);

    expect(ErasureRequest::query()->find($kept->id))->not->toBeNull()->and(ErasureRequest::withTrashed()->count())->toBe(2);
})->group('INV-004');

it('does not execute anything when importing', function () {
    Event::fake([ErasureRequested::class]);
    $due = pending(1)->withState(null, null, at('2020-01-01'), at('2020-01-01'));
    writeSource($this->source, [$due]);

    importer()->import([$this->source]);

    Event::assertNotDispatched(ErasureRequested::class);
    expect(ErasureRequest::query()->sole()->executed_at)->toBeNull();
})->group('INV-041');

it('does not let an older pending copy reactivate a cancelled request', function () {
    $base = pending(3);
    $cancelled = ErasureRequest::query()->forceCreate(withState($base, deleted: '2026-03-01')->toModelAttributes());
    writeSource($this->source, [$base]);

    $result = importer()->import([$this->source]);

    expect($result->unchanged)->toBe(1)
        ->and(ErasureRequest::withTrashed()->findOrFail($cancelled->id)->trashed())->toBeTrue();
})->group('INV-019', 'INV-062', 'INV-054');

it('incorporates a cancellation that only exists in the journal into the database', function () {
    $base = pending(4);
    ErasureRequest::query()->forceCreate($base->toModelAttributes());
    writeSource($this->source, [$base, withState($base, deleted: '2026-03-05')]);

    $result = importer()->import([$this->source]);

    expect($result->merged)->toBe(1)
        ->and(ErasureRequest::withTrashed()->findOrFail($base->id)->deleted_at->toDateString())->toBe('2026-03-05')
        ->and(ErasureRequest::query()->count())->toBe(0);
})->group('INV-053', 'INV-054', 'INV-018');

it('keeps the oldest cancellation, the newest execution and the oldest creation', function () {
    $base = pending(5);
    ErasureRequest::query()->forceCreate(withState($base, executed: '2026-05-01', deleted: '2026-04-10', created: '2026-01-02', updated: '2026-05-01')->toModelAttributes());
    writeSource($this->source, [withState($base, executed: '2026-06-01', deleted: '2026-04-01', created: '2026-01-01', updated: '2026-04-01')]);

    importer()->import([$this->source]);

    $row = ErasureRequest::withTrashed()->findOrFail($base->id);

    expect($row->executed_at->toDateString())->toBe('2026-06-01')
        ->and($row->deleted_at->toDateString())->toBe('2026-04-01')
        ->and($row->created_at->toDateString())->toBe('2026-01-01')
        ->and($row->updated_at->toDateString())->toBe('2026-05-01');
})->group('INV-036', 'INV-074', 'INV-076');

it('never lowers executed_at nor makes an executed request pending', function () {
    $base = pending(6);
    ErasureRequest::query()->forceCreate(withState($base, executed: '2026-06-01')->toModelAttributes());
    writeSource($this->source, [$base, withState($base, executed: '2026-05-01')]);

    importer()->import([$this->source]);

    expect(ErasureRequest::query()->findOrFail($base->id)->executed_at->toDateString())->toBe('2026-06-01');
})->group('INV-036');

it('warns, keeps both dates and lets the cancellation prevail when sources say executed and cancelled', function () {
    Event::fake([ErasureConflictDetected::class]);
    $base = pending(7);
    writeSource($this->source, [withState($base, executed: '2026-06-01')]);
    writeSource($this->other, [withState($base, deleted: '2026-06-02')]);

    $result = importer()->import([$this->source, $this->other]);

    $row = ErasureRequest::withTrashed()->findOrFail($base->id);

    expect($result->warnings)->toBe(1)
        ->and($result->hasErrors())->toBeFalse()
        ->and($result->conflicts)->toBe(0)
        ->and($row->trashed())->toBeTrue()
        ->and($row->executed_at->toDateString())->toBe('2026-06-01')
        ->and($row->deleted_at->toDateString())->toBe('2026-06-02');

    Event::assertDispatched(ErasureConflictDetected::class, fn ($e) => $e->type === ConflictType::ExecutedAndCancelled && $e->id === $base->id);

    $line = collect($this->journalLines())->last();
    expect($line['executed_at'])->not->toBeNull()->and($line['deleted_at'])->not->toBeNull();
})->group('INV-020', 'INV-074', 'INV-076');

it('does not merge nor import representations with identity conflicts and detects them every time', function () {
    Event::fake([ErasureConflictDetected::class]);
    $base = pending(8);
    $row = ErasureRequest::query()->forceCreate($base->toModelAttributes());
    $tampered = ErasureRecord::make(
        $base->id, $base->connection, $base->container, $base->model, $base->recordId.'999',
        ErasureStrategy::Custom, ['x' => 1], $base->effectiveAt, at('2026-06-01'), $base->createdAt, $base->updatedAt, null,
    );
    writeSource($this->source, [$tampered]);
    $before = dbState();

    $first = importer()->import([$this->source]);
    $second = importer()->import([$this->source]);

    expect($first->conflicts)->toBe(1)
        ->and($second->conflicts)->toBe(1)
        ->and($first->hasErrors())->toBeTrue()
        ->and(dbState())->toBe($before)
        ->and(lineCount($this->current))->toBe(0)
        ->and($row->fresh()->executed_at)->toBeNull();

    Event::assertDispatchedTimes(ErasureConflictDetected::class, 2);
    Event::assertDispatched(ErasureConflictDetected::class, fn ($e) => $e->type === ConflictType::Identity && in_array('record_id', $e->fields, true));
})->group('INV-005', 'INV-006', 'INV-052');

it('detects identity conflicts between sources and imports none of them, whatever the order', function () {
    $base = pending(9);
    $other = ErasureRecord::make(
        $base->id, $base->connection, $base->container, $base->model, $base->recordId,
        $base->strategy, $base->payload, $base->effectiveAt->addDay(), null, $base->createdAt, $base->updatedAt, null,
    );
    writeSource($this->source, [$base]);
    writeSource($this->other, [$other]);

    $ab = importer()->import([$this->source, $this->other]);
    $ba = importer()->import([$this->other, $this->source]);

    expect($ab->conflicts)->toBe(1)->and($ba->conflicts)->toBe(1)->and(ErasureRequest::withTrashed()->count())->toBe(0);
})->group('INV-006', 'INV-003');

it('imports valid lines, counts the invalid ones and keeps going', function () {
    $a = pending(10);
    $b = pending(11);
    mkdir(dirname($this->source), 0775, true);
    file_put_contents($this->source, $a->toJsonLine()."\n{\"version\":1,\"id\":\nnot json\n".$b->toJsonLine()."\n");

    $result = importer()->import([$this->source]);

    expect($result->read)->toBe(4)
        ->and($result->invalid)->toBe(2)
        ->and($result->inserted)->toBe(2)
        ->and($result->hasErrors())->toBeTrue()
        ->and($result->messages)->not->toBeEmpty();
})->group('INV-013', 'INV-005');

it('does not recover expired requests that are not in the database', function () {
    $old = withState(pending(12), executed: '1990-01-01');
    $fresh = withState(pending(13), executed: '2026-01-01');
    writeSource($this->source, [$old, $fresh]);

    $result = importer()->import([$this->source]);

    expect($result->expired)->toBe(1)
        ->and($result->inserted)->toBe(1)
        ->and(ErasureRequest::withTrashed()->find($old->id))->toBeNull()
        ->and(lineCount($this->current))->toBe(1);
})->group('INV-091');

it('recovers an old request whose final state is unknown instead of dropping it for its age', function () {
    $ancient = pending(14)->withState(null, null, at('1990-01-01'), at('1990-01-01'));
    writeSource($this->source, [$ancient]);

    $result = importer()->import([$this->source]);

    expect($result->inserted)->toBe(1)->and(ErasureRequest::query()->find($ancient->id))->not->toBeNull();
})->group('INV-092');

it('does not rewrite its own journal and does not read what it appends', function () {
    $a = pending(15);
    $b = withState(pending(16), deleted: '2026-02-02');
    writeSource($this->current, [$a, $b]);
    $before = file_get_contents($this->current);

    $result = importer()->import([$this->current]);

    expect($result->inserted)->toBe(2)
        ->and($result->read)->toBe(2)
        ->and(file_get_contents($this->current))->toBe($before)
        ->and(dbState())->toHaveCount(2);

    $again = importer()->import([$this->current]);

    expect($again->unchanged)->toBe(2)->and(file_get_contents($this->current))->toBe($before);
})->group('INV-056', 'INV-008', 'INV-038');

it('adds database knowledge missing from the own journal only when the journal is a source with less information', function () {
    $base = pending(17);
    writeSource($this->current, [$base]);
    ErasureRequest::query()->forceCreate(withState($base, executed: '2026-06-01')->toModelAttributes());

    importer()->import([$this->current]);

    $lines = $this->journalLines();

    expect($lines)->toHaveCount(2)->and($lines[1]['executed_at'])->not->toBeNull();

    importer()->import([$this->current]);

    expect(lineCount($this->current))->toBe(2);
})->group('INV-075');

it('combines several sources so the journal ends up with all the information', function () {
    $second = $this->journalDir.'/second/erasure-log.jsonl';
    $x = pending(18);
    $y = pending(19);
    writeSource($this->current, [$x]);
    writeSource($second, [$y, withState($x, deleted: '2026-02-01')]);

    $result = importer()->import([$this->current, $second]);

    expect($result->inserted)->toBe(2)
        ->and(ErasureRequest::withTrashed()->findOrFail($x->id)->trashed())->toBeTrue();

    $lines = $this->journalLines($this->current);
    $xFold = (new Reconciler)->mergeAll(array_map(fn ($l) => ErasureRecord::fromArray($l), array_values(array_filter($lines, fn ($l) => $l['id'] === $x->id))));

    expect(collect($lines)->pluck('id')->unique()->sort()->values()->all())->toBe(collect([$x->id, $y->id])->sort()->values()->all())
        ->and($xFold->record->deletedAt)->not->toBeNull();

    $size = lineCount($this->current);
    $again = importer()->import([$this->current, $second]);

    expect($again->unchanged)->toBe(2)->and(lineCount($this->current))->toBe($size);
})->group('INV-037', 'INV-075');

it('recovers from a journal without needing the original database', function () {
    $records = [pending(20), withState(pending(21), executed: '2026-06-01'), withState(pending(22), deleted: '2026-06-02')];
    writeSource($this->source, $records);

    $result = importer()->import([$this->source]);

    expect($result->inserted)->toBe(3);

    foreach ($records as $record) {
        expect(ErasureRecord::fromModel(ErasureRequest::withTrashed()->findOrFail($record->id))->equals($record))->toBeTrue();
    }
})->group('INV-038');

it('gives the same database whatever the order of sources and lines and the size of the buckets', function () {
    foreach ([101, 102, 103, 104, 105] as $seed) {
        $gen = new RandomRecords($seed);
        $base = [];

        for ($i = 0; $i < 12; $i++) {
            $base[] = $gen->record();
        }

        $variants = [];

        foreach ($base as $record) {
            $variants[] = $record;
            $variants[] = $gen->variantOf($record);
            $variants[] = $gen->variantOf($record);
        }

        $reference = null;

        foreach ([['bucket' => Importer::BUCKET_BYTES, 'shuffle' => 1], ['bucket' => 9000, 'shuffle' => 2], ['bucket' => 3000, 'shuffle' => 3]] as $variant) {
            ErasureRequest::withinPackageOperation(fn () => ErasureRequest::withTrashed()->forceDelete());
            @unlink($this->current);

            $lines = $variants;
            mt_srand($variant['shuffle']);
            shuffle($lines);
            $half = intdiv(count($lines), 2);

            @unlink($this->source);
            @unlink($this->other);
            writeSource($this->source, array_slice($lines, 0, $half));
            writeSource($this->other, array_slice($lines, $half));

            $order = $variant['shuffle'] % 2 === 0 ? [$this->other, $this->source] : [$this->source, $this->other];

            importer($variant['bucket'])->import($order);

            $state = dbState();
            $reference ??= $state;

            expect($state)->toBe($reference, "seed {$seed} bucket {$variant['bucket']}");
        }
    }
})->group('INV-003', 'INV-066', 'INV-070', 'INV-071', 'INV-072', 'INV-073', 'INV-077');

it('fails when a source does not exist', function () {
    importer()->import([$this->journalDir.'/missing.jsonl']);
})->throws(JournalException::class);

it('reports a request that is locked by another process as failed and keeps going', function () {
    $a = pending(30);
    $b = pending(31);
    writeSource($this->source, [$a, $b]);
    $importer = new Importer(app(Journal::class), app(Reconciler::class), app(RetentionPolicy::class), app('events'), new RequestLock(app('cache'), 0), app(ImportLock::class), app('config'));
    $held = Cache::getStore()->lock('laravel-data-erasure:request:'.$a->id, 30);
    $held->get();

    try {
        $result = $importer->import([$this->source]);
    } finally {
        $held->release();
    }

    expect($result->failed)->toBe(1)->and($result->inserted)->toBe(1)->and($result->hasErrors())->toBeTrue();
})->group('INV-023', 'INV-039');

it('imports with the journal disabled without writing it', function () {
    config()->set('data-erasure.journal.enabled', false);
    writeSource($this->source, [pending(32)]);

    $result = importer()->import([$this->source]);

    expect($result->inserted)->toBe(1)->and(file_exists($this->current))->toBeFalse();
});

it('reports a journal destination that cannot receive the recovered request', function () {
    mkdir($this->journalDir, 0775, true);
    mkdir($this->current);
    writeSource($this->source, [pending(33)]);

    $result = importer()->import([$this->source]);

    expect($result->inserted)->toBe(1)->and($result->journalFailures)->toBe(1)->and($result->hasErrors())->toBeTrue();
})->group('INV-010');

it('ignores unknown fields such as a future hash', function () {
    $record = pending(34);
    mkdir(dirname($this->source), 0775, true);
    file_put_contents($this->source, json_encode($record->toArray() + ['hash' => 'abc', 'future' => ['x' => 1]])."\n");

    expect(importer()->import([$this->source])->inserted)->toBe(1);
});

it('rejects lines whose connection is not defined in the application', function () {
    $record = pending(40);
    $unknown = ErasureRecord::fromArray(array_merge($record->toArray(), ['connection' => 'does-not-exist']));
    writeSource($this->source, [$unknown]);

    $result = importer()->import([$this->source]);

    expect($result->invalid)->toBe(1)
        ->and($result->inserted)->toBe(0)
        ->and($result->hasErrors())->toBeTrue()
        ->and(ErasureRequest::withTrashed()->count())->toBe(0);
});

it('keeps but warns about old requests without a known final state', function () {
    $old = withState(pending(41), null, null, '2000-01-01', '2000-01-01');
    $recent = pending(42);
    writeSource($this->source, [$old, $recent]);

    $result = importer()->import([$this->source]);

    expect($result->inserted)->toBe(2)
        ->and($result->uncertain)->toBe(1)
        ->and($result->hasErrors())->toBeFalse()
        ->and(implode("\n", $result->messages))->toContain($old->id);
});
