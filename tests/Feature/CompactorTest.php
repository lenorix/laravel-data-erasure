<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Journal\Compactor;
use Lenorix\LaravelDataErasure\Journal\JournalDestination;
use Lenorix\LaravelDataErasure\Journal\JournalReader;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function compactor(int $bucket = 33_554_432): Compactor
{
    return new Compactor(new Reconciler, $bucket);
}

function expiredFor(): Closure
{
    $policy = app(RetentionPolicy::class);

    return fn (ErasureRecord $record): bool => $policy->isExpired($record);
}

function readAll(string $path): array
{
    $out = [];

    foreach ((new JournalReader($path))->lines() as $line) {
        $out[$line->record->id] = $line->record;
    }

    return $out;
}

beforeEach(function () {
    $this->path = $this->journalDir.'/erasure-log.jsonl';
    $this->destination = new JournalDestination($this->path, false);
});

it('drops expired requests, keeps the rest and folds duplicates preserving both dates', function () {
    $old = withState((new RandomRecords(1))->record(), executed: '1990-01-01', created: '1989-01-01');
    $pending = withState((new RandomRecords(2))->record(), created: '2026-01-01');
    $both = withState((new RandomRecords(3))->record(), executed: '2026-05-01', deleted: '2026-06-01', created: '2026-01-01');
    writeSource($this->path, [$old, $pending, withState($both, executed: '2026-05-01', created: '2026-01-01'), $both, $pending]);

    $result = compactor()->compact($this->destination, expiredFor(), false);

    $after = readAll($this->path);

    expect($result->kept)->toBe(2)->and($result->expired)->toBe(1)
        ->and(array_keys($after))->toEqualCanonicalizing([$pending->id, $both->id])
        ->and($after[$both->id]->executedAt)->not->toBeNull()
        ->and($after[$both->id]->deletedAt)->not->toBeNull()
        ->and(lineCount($this->path))->toBe(2);
})->group('INV-087', 'INV-088');

it('keeps pending requests however old they are', function () {
    $ancient = (new RandomRecords(4))->record()->withState(null, null, at('1980-01-01'), at('1980-01-01'));
    writeSource($this->path, [$ancient]);

    $result = compactor()->compact($this->destination, expiredFor(), false);

    expect($result->kept)->toBe(1)->and($result->expired)->toBe(0);
})->group('INV-080', 'INV-087');

it('carries over and reports lines it does not understand', function () {
    $a = (new RandomRecords(5))->record()->withState(null, null, at('2026-01-01'), at('2026-01-01'));
    writeSource($this->path, [$a]);
    file_put_contents($this->path, "garbage\n", FILE_APPEND);

    $result = compactor()->compact($this->destination, expiredFor(), false);

    expect($result->invalidLines)->toBe(1)->and(lineCount($this->path))->toBe(2)->and(file_get_contents($this->path))->toContain('garbage');
});

it('gives the same result whatever the bucket size', function () {
    $records = [];

    for ($i = 1; $i <= 25; $i++) {
        $records[] = (new RandomRecords($i))->record();
    }

    writeSource($this->path, $records);
    copy($this->path, $this->path.'.copy');

    compactor()->compact($this->destination, expiredFor(), false);
    $big = readAll($this->path);

    $other = new JournalDestination($this->path.'.copy', false);
    compactor(2000)->compact($other, expiredFor(), false);
    $small = readAll($this->path.'.copy');

    expect(array_keys($small))->toEqualCanonicalizing(array_keys($big));

    foreach ($big as $id => $record) {
        expect($small[$id]->equals($record))->toBeTrue();
    }
});

it('leaves the original journal untouched when something fails before the swap', function () {
    writeSource($this->path, [(new RandomRecords(6))->record(), (new RandomRecords(7))->record()]);
    $before = file_get_contents($this->path);

    expect(fn () => compactor()->compact($this->destination, expiredFor(), false, fn () => throw new RuntimeException('boom')))
        ->toThrow(JournalException::class)
        ->and(file_get_contents($this->path))->toBe($before)
        ->and(glob($this->journalDir.'/*.tmp'))->toBe([]);
})->group('INV-089');

it('leaves the original journal untouched when the swap itself fails', function () {
    writeSource($this->path, [(new RandomRecords(8))->record()]);
    $before = file_get_contents($this->path);

    $swapFails = fn (string $tmp) => (function () use ($tmp) {
        unlink($tmp);
        mkdir($tmp); // rename of a directory over a file fails
    })();

    expect(fn () => compactor()->compact($this->destination, expiredFor(), false, $swapFails))->toThrow(JournalException::class)
        ->and(file_get_contents($this->path))->toBe($before);
})->group('INV-089');

it('refuses to compact a journal with an identity conflict and leaves it untouched', function () {
    $a = (new RandomRecords(9))->record();
    $b = ErasureRecord::make($a->id, $a->connection, $a->container, $a->model, $a->recordId.'x', $a->strategy, $a->payload, $a->effectiveAt, null, $a->createdAt, $a->updatedAt, null);
    writeSource($this->path, [$a, $b]);
    $before = file_get_contents($this->path);

    expect(fn () => compactor()->compact($this->destination, expiredFor(), false))->toThrow(JournalException::class)
        ->and(file_get_contents($this->path))->toBe($before);
})->group('INV-089', 'INV-052');

it('does nothing for a journal that does not exist', function () {
    $result = compactor()->compact($this->destination, expiredFor(), false);

    expect($result->kept)->toBe(0)->and(file_exists($this->path))->toBeFalse();
});

it('does not lose lines appended by other processes while it compacts', function () {
    mkdir($this->journalDir, 0775, true);
    $workers = 3;
    $perWorker = 120;
    $processes = [];

    for ($w = 0; $w < $workers; $w++) {
        $processes[] = proc_open([PHP_BINARY, __DIR__.'/../Support/append_records_worker.php', $this->path, (string) $w, (string) $perWorker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    }

    $running = true;
    $rounds = 0;

    while ($running) {
        compactor()->compact($this->destination, expiredFor(), false);
        $rounds++;
        $running = false;

        foreach ($processes as $process) {
            $running = $running || proc_get_status($process)['running'];
        }
    }

    foreach ($processes as $process) {
        expect(proc_close($process))->toBe(0);
    }

    compactor()->compact($this->destination, expiredFor(), false);

    expect(count(readAll($this->path)))->toBe($workers * $perWorker)->and($rounds)->toBeGreaterThan(0);
})->group('INV-090');

it('does not block appends while it reads, and keeps what is appended meanwhile', function () {
    $gen = new RandomRecords(90);
    $old = withState($gen->record(), null, null, '2020-01-01', '2020-01-01');
    $late = withState($gen->record(), null, null, '2026-01-01', '2026-01-01');
    writeSource($this->path, [$old]);
    $appended = false;

    $isExpired = function (ErasureRecord $record) use (&$appended, $late): bool {
        if (! $appended) {
            $appended = true;
            // Would deadlock if compaction held the append lock while it reads.
            $this->destination->file->append($late->toJsonLine());
        }

        return false;
    };

    $result = compactor()->compact($this->destination, $isExpired, false);

    expect(readAll($this->path))->toHaveKeys([$old->id, $late->id])
        ->and($result->kept)->toBe(1);
})->group('INV-089');

it('copies in a catch-up pass, before locking, what is appended during the read', function () {
    $gen = new RandomRecords(91);
    writeSource($this->path, [withState($gen->record(), null, null, '2026-01-01', '2026-01-01')]);
    $extra = array_map(fn () => withState($gen->record(), null, null, '2026-01-01', '2026-01-01'), range(1, 6));
    $done = false;

    $isExpired = function () use (&$done, $extra): bool {
        if (! $done) {
            $done = true;

            foreach ($extra as $record) {
                $this->destination->file->append($record->toJsonLine());
            }
        }

        return false;
    };

    // A 1-byte locked tail forces the unlocked catch-up pass instead of the final copy.
    (new Compactor(new Reconciler, 33_554_432, 1))->compact($this->destination, $isExpired, false);

    expect(count(readAll($this->path)))->toBe(7)->and(lineCount($this->path))->toBe(7);
})->group('INV-089');

it('lets only one compaction run at a time without blocking appends', function () {
    $this->destination->file->withCompactionLock(function () {
        $other = fopen($this->path.'.compact.lock', 'c');

        expect(flock($other, LOCK_EX | LOCK_NB))->toBeFalse();
        fclose($other);

        $this->destination->file->append(withState((new RandomRecords(92))->record(), null, null, '2026-01-01', '2026-01-01')->toJsonLine());
    });

    expect(lineCount($this->path))->toBe(1);
})->group('INV-089');
