<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Journal\JournalFile;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/erasure-journal-'.bin2hex(random_bytes(6));
    $this->path = $this->dir.'/sub/erasure-log.jsonl';
});

afterEach(function () {
    if (is_dir($this->dir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->dir);
    }
});

it('creates the directory and the file and appends newline-terminated lines', function () {
    $journal = new JournalFile($this->path);

    $journal->append('{"a":1}');
    $journal->append('{"a":2}');

    expect(file_get_contents($this->path))->toBe("{\"a\":1}\n{\"a\":2}\n")
        ->and(file_exists($this->path.'.lock'))->toBeTrue();
})->group('INV-011');

it('does not need the file to exist beforehand', function () {
    $journal = new JournalFile($this->path);

    expect($journal->exists())->toBeFalse();

    $journal->append('{}');

    expect($journal->exists())->toBeTrue();
});

it('starts a new line after a partially written one', function () {
    mkdir(dirname($this->path), 0775, true);
    file_put_contents($this->path, "{\"ok\":1}\n{\"broken\":");

    (new JournalFile($this->path))->append('{"ok":2}');

    expect(file_get_contents($this->path))->toBe("{\"ok\":1}\n{\"broken\":\n{\"ok\":2}\n");
})->group('INV-061', 'INV-013');

it('does not add a blank line when the file already ends with a newline', function () {
    mkdir(dirname($this->path), 0775, true);
    file_put_contents($this->path, "{\"ok\":1}\n");

    (new JournalFile($this->path))->append('{"ok":2}');

    expect(file_get_contents($this->path))->toBe("{\"ok\":1}\n{\"ok\":2}\n");
});

it('rejects lines with line breaks', function (string $line) {
    (new JournalFile($this->path))->append($line);
})->with(["a\nb", "a\rb"])->throws(JournalException::class);

it('syncs to disk after every write when fsync is enabled', function () {
    $calls = 0;
    $journal = new JournalFile($this->path, true, function ($handle) use (&$calls): bool {
        $calls++;

        return true;
    });

    $journal->append('{}');
    $journal->append('{}');

    expect($calls)->toBe(2);
})->group('INV-011');

it('does not sync when fsync is disabled', function () {
    $calls = 0;
    $journal = new JournalFile($this->path, false, function ($handle) use (&$calls): bool {
        $calls++;

        return true;
    });

    $journal->append('{}');

    expect($calls)->toBe(0);
});

it('reports a failing sync', function () {
    (new JournalFile($this->path, true, fn ($handle): bool => false))->append('{}');
})->throws(JournalException::class);

it('reports an unwritable location', function () {
    mkdir($this->dir);
    file_put_contents($this->dir.'/sub', 'a file where a directory should be');

    (new JournalFile($this->path))->append('{}');
})->throws(JournalException::class);

it('runs a callback under the lock and releases it afterwards', function () {
    $journal = new JournalFile($this->path);

    $result = $journal->withLock(fn () => 'done');

    $probe = fopen($journal->lockPath(), 'c');

    expect($result)->toBe('done')
        ->and(flock($probe, LOCK_EX | LOCK_NB))->toBeTrue();
    fclose($probe);
});

it('releases the lock when the callback throws', function () {
    $journal = new JournalFile($this->path);

    try {
        $journal->withLock(fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    $probe = fopen($journal->lockPath(), 'c');

    expect(flock($probe, LOCK_EX | LOCK_NB))->toBeTrue();
    fclose($probe);
});

it('does not interleave lines written by concurrent processes', function () {
    mkdir(dirname($this->path), 0775, true);

    $workers = 4;
    $perWorker = 150;
    $processes = [];

    for ($w = 0; $w < $workers; $w++) {
        $processes[] = proc_open(
            [PHP_BINARY, __DIR__.'/../Support/append_worker.php', $this->path, (string) $w, (string) $perWorker],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
    }

    foreach ($processes as $process) {
        expect(proc_close($process))->toBe(0);
    }

    $lines = file($this->path, FILE_IGNORE_NEW_LINES);
    $seen = [];

    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        expect($decoded)->toBeArray();
        $seen["{$decoded['worker']}-{$decoded['n']}"] = true;
    }

    expect($lines)->toHaveCount($workers * $perWorker)
        ->and($seen)->toHaveCount($workers * $perWorker);
})->group('INV-012', 'INV-090');
