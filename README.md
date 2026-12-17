# Data erasure for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)
[![Tests](https://github.com/lenorix/laravel-data-erasure/actions/workflows/run-tests.yml/badge.svg)](https://github.com/lenorix/laravel-data-erasure/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)

Records data-erasure requests, keeps them in two independent places, and **reapplies them after a backup is restored**, so erased data does not come back.

It helps you comply with erasure obligations (GDPR, LGPD, CCPA/CPRA, PIPL, APPI, PDPA…), but it is deliberately neutral: it imposes no legal requirement and gives no legal advice.

**Requirements:** PHP 8.4+, Laravel 12 or 13, and a cache driver with locks shared by every process and server (`database`, `redis` or `memcached`).

## The problem

You erase a person's data. Months later you restore a backup that still contains it. Unless something remembers the erasure and applies it again, the data is back.

This package stores every request in:

1. a table, `erasure_requests`, and
2. an append-only **JSONL journal** that lives outside the database.

After a restore you import the journal and **replay** the requests.

## Installation

```bash
composer require lenorix/laravel-data-erasure

php artisan vendor:publish --tag="data-erasure-migrations"
php artisan migrate

php artisan vendor:publish --tag="data-erasure-config"
```

Configuration (`config/data-erasure.php`):

```php
return [
    'database' => [
        'connection' => null,            // where requests are stored (null = default connection)
        'table' => 'erasure_requests',
    ],
    'journal' => [
        'enabled' => true,
        'path' => storage_path('erasure/erasure-log.jsonl'),  // local file of this machine
        'fsync' => true,
    ],
    'defaults' => [
        'effective_delay_days' => 7,     // delay before a request is executed when no date is given (0 = immediately)
    ],
    'execution' => [
        'lock_seconds' => 120,           // longer than your slowest strategy or listener
    ],
    'batches' => [
        'cancel_margin_seconds' => 5,    // a batch cannot be cancelled this close to its effective date
    ],
    'retention' => [
        'years' => 20,                   // null disables automatic pruning
    ],
];
```

## Quick start

The most common case: a user asks you to delete their account.

**1. Run the executor on a schedule** (`routes/console.php`):

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('erasure:process')->everyMinute()->withoutOverlapping();
Schedule::command('erasure:prune')->daily()->withoutOverlapping();
```

**2. Register the request where the user asks for the deletion:**

```php
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;

LaravelDataErasure::model($user)->delete()->register();
```

That is all your code does. The request is saved in the table and in the journal file (`storage/erasure/erasure-log.jsonl`). Nothing is erased yet: by default a request becomes effective 7 days after it is registered (`defaults.effective_delay_days`), which is the window to cancel it. Pass `->effectiveAt(now())` to erase at the next run of the scheduler.

**3. The scheduler executes it.** `erasure:process` deletes the row. To erase more than a row (related data, files, a search index, a CRM), use a [custom strategy](#custom-strategy-your-own-logic) instead of `delete()`.

**4. Keep a copy outside the reach of a restore** and learn how to recover before you need it:

```bash
php artisan erasure:export /safe/erasure-requests.jsonl      # run it with your backups
```

See [Recovering after a restore](#recovering-after-a-restore).

## Registering a request

```php
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;

// From a model (connection, table, key and morph alias are taken from it)
LaravelDataErasure::model($user)->register();

// From a table, with a date in the future
LaravelDataErasure::table('users')
    ->connection('mysql')
    ->whereKey(42)
    ->effectiveAt(now()->addDays(30))
    ->register();

// Generic strategies
LaravelDataErasure::model($user)->delete()->register();                       // physical delete
LaravelDataErasure::model($user)->redact(['email' => null, 'phone' => null])->register();
```

`delete()`, `redact()` and `custom()` only choose the strategy. **Nothing is erased until the request is executed**, and without `effectiveAt()` that happens after `defaults.effective_delay_days` (7 days). The default strategy is `custom`, so forgetting to choose one never deletes a row.

`register()` returns a `PersistenceResult`. Writing is best effort: the journal is written first, then the database, and one side failing does not discard the other. Check `$result->degraded()`; it throws `PersistenceFailedException` only if **both** failed. A degraded registration repairs itself: see "Self-repair" below.

Cancel a request that has not been executed yet:

```php
LaravelDataErasure::cancel($requestId);   // or $request->delete()
```

A cancellation is final and idempotent: there is no `restore()`, and it is refused once the request was executed. To erase again, register a new request.

Cancelling is the other way round from registering. `cancel()` writes the database first and the journal after the commit, and it needs the database: if the database fails it throws and nothing was written anywhere, so a cancellation never exists only in the journal (where the executor does not look). If the journal fails afterwards the cancellation stands, `$result->degraded()` tells you, and the self-repair writes the line. Registering writes the journal first because a partial registration only delays an execution; cancelling writes it last because a partial cancellation must stay cancelled.

- Inside a transaction of your own, a cancellation only takes effect when it commits: the journal line and `ErasureCancelled` wait for the commit and never happen on a rollback, so the scheduler can still execute the request until then.
- A listener that throws never hides the other events: all are dispatched and the first exception reaches you; the cancellation stands.
- If a strategy or listener runs longer than `execution.lock_seconds` (120), the lock of the request expires and a cancellation can slip in while it runs: the execution is then recorded next to the cancellation (which prevails for a replay) and `erasure:process` warns. Set that value above your slowest strategy.

## Erasing across several tables: batches

A real erasure request usually touches several tables: rows to delete, columns to blank, values to replace. `delete()` and `redact()` act on **one table and one column = value** (so `whereKey($userId, 'user_id')` can match many rows). To erase in several tables as **one** erasure, register a batch:

```php
$batch = LaravelDataErasure::batch()
    ->effectiveAt(now()->addDays(2))              // one date for the whole batch
    ->add(fn ($e) => $e->table('orders')->whereKey($userId, 'user_id')->delete())
    ->add(fn ($e) => $e->table('profiles')->whereKey($userId, 'user_id')->redact(['bio' => null, 'avatar' => null]))
    ->add(fn ($e) => $e->model($user)->delete())  // last, as it is last in the order
    ->register();

$batch->id;   // the group id: keep it wherever your application tracks the erasure
```

Each operation is an independent request (own ULID, own line in the journal); the batch only relates them with a shared `group_id` and a single `effective_at`. `add()` also accepts an already built operation. A batch needs at least one operation, and it is written to the journal together, in order.

- **Order:** operations run in the order they were added (by ULID), and **one does not run while an earlier operation of its batch is not executed**. If an operation fails, is locked by another process or cannot be recorded, the rest of the batch waits: `erasure:process` counts those operations as waiting, names the one that holds them back, and the next run tries that one first and then the rest. This is what lets a step depend on an earlier one (for example, erasing in an external service before the local rows that identify the person there). In a replay the same applies within the run. The operations of other batches and the requests that belong to no batch are not held back.
- **Progress:** `LaravelDataErasure::batch($id)->status()` returns `executed` of `total` (`$status->progress()` is `"1/3"`) and a `BatchState`: `NotStarted`, `Partial`, `Complete` or `Cancelled`.
- **Cancelling:** `LaravelDataErasure::batch($id)->cancel()` cancels the whole batch or nothing. It is refused once any operation was executed, and from `cancel_margin_seconds` (5 by default) before the effective date, so the executor can never be running it. Without `effectiveAt()` the batch becomes effective after `defaults.effective_delay_days` (7), which is the window to cancel it; with `effectiveAt(now())` there is none. One operation of a batch cannot be cancelled alone.
- **Pruning:** a batch is forgotten as a unit, when all of its operations have expired.
- Recovery needs nothing special: every operation carries its `group_id` in the journal.
- **Limits to know.** An operation that keeps failing holds the rest of its batch, and a batch cannot be cancelled once its date is near (`cancel_margin_seconds`) or any of its operations ran, so the way out is to fix the cause. The batch stores no size, so a missing operation cannot be told from one that never existed (a partial import or repair can leave a later operation without the earlier one, and it will run). With `erasure:replay --connection`, a sibling of another connection is outside the filter and does not hold the others. The batch stores no size: `Complete` means "every request that exists was executed". A crash in the middle of the journal write, or an identity conflict on one request while importing, can leave a batch with fewer operations that still reads `Complete`; keep the number you registered if that matters to you. A batch reads `Cancelled` as soon as one request is cancelled, even if another one ran before: the cancellation prevails.

## Executing requests

```bash
php artisan erasure:process      # executes pending requests whose effective date has arrived
```

```php
Schedule::command('erasure:process')->everyMinute()->withoutOverlapping();
Schedule::command('erasure:prune')->daily()->withoutOverlapping();
```

### Self-repair

Registering writes the journal and the database, and one side can fail while the other succeeds (`$result->degraded()`). You do not have to retry anything: before executing, `erasure:process` compares both sides and completes the one that lacks a request, keeping its ULID.

- **When:** on the next run after a write was left degraded, and every 5 minutes as a safety net. Otherwise it costs a read of the cache.
- **What it looks at:** only what changed recently. The window starts where the last pass that finished without problems started (10 minutes earlier, because the clocks of several servers differ), so after a long outage it widens by itself, up to 7 days; with no memory of a previous pass it looks 24 hours back. It reads only the end of the journal, so its cost does not grow with the size of the file.
- **Limits per pass:** at most 500 repairs, 100 failures and 50,000 requests read (a bound on memory); the next pass goes on. Two passes never run at once, and it does nothing while an import runs.
- **It never holds back an execution:** the database decides what is executed. If the repair cannot finish, the run still executes and exits with an error so that you notice it.
- A request that is different in the database and in the journal is reported, never overwritten: use `erasure:import`. For a check of everything, not only what is recent, run `erasure:import` on your own journal.


### Custom strategy (your own logic)

```php
use Lenorix\LaravelDataErasure\Events\ErasureRequested;

Event::listen(function (ErasureRequested $event) {
    if (! $event->isModel(Contact::class)) {
        return;                       // not mine: just return (never `return false`)
    }

    // erase or anonymise the contact, documents, search index, CRM…

    $event->confirm();                // tell the package it is done
});
```

A request is marked as executed only if **at least one listener confirmed** and **none threw**. Otherwise it stays pending and `ErasureFailed` is emitted. Listeners run synchronously. If you queue work, you decide when to call `confirm()`.

Important:

- **Do not `return false`** from a listener that does not handle the request: Laravel stops calling the remaining listeners and nobody would confirm it.
- The package cannot know that a listener is missing. Covering every place that holds personal data is your responsibility.
- Strategies must be **idempotent**: a request can be applied again by replay.
- In replay, `$event->mode` is `ErasureExecutionMode::Replay`. External services (a payment provider, a CRM…) are not restored by your backup, so decide there whether to repeat their calls.

## Recovering after a restore

```bash
# 1. Restore your database backup, then bring the requests back
php artisan erasure:import /safe/erasure-log.jsonl /safe/older-log.jsonl

# 2. Import does NOT erase anything. Replay is mandatory:
php artisan erasure:replay
php artisan erasure:replay --connection=mysql      # only data of one connection
php artisan erasure:replay --since=2026-12-01      # only requests not executed or executed since the backup date
```

`--since` is an optimization: it trusts the date you give and skips what was executed before it. When in doubt, or for a disaster recovery, run `erasure:replay` without a filter: replay is safe to repeat.

- Import reconciles any number of sources with the table: it never deletes requests, never reactivates a cancelled one, never lowers `executed_at`, and gives the same result in any order. New information is also written to your current journal.
- If two representations of the same ULID disagree on what the request is (record, strategy, payload, effective date…), they are **not merged**: the command reports the conflict and exits with an error.
- A request executed in one source and cancelled in another stays cancelled, keeps both dates and only produces a warning.
- Replay ignores `executed_at`, because a restored backup proves nothing about the data. It still respects cancellations and effective dates.

Exit codes: errors (conflicts, invalid lines, failures) make the command fail; warnings do not.

While `erasure:import` runs the package holds a lock: `erasure:process`, `erasure:replay` and `erasure:prune` check it before each request (one already running finishes first) and stop when it is held, saying so. `erasure:process` and `erasure:prune` then exit successfully and run again on their next turn; `erasure:replay` exits with an error so that a restore script notices. Two imports cannot overlap. If an import is killed, the lock expires by itself after 2 hours, or release it sooner with `php artisan erasure:import-unlock` (only if the import is really dead).


### Step by step

The journal is a plain file (`storage/erasure/erasure-log.jsonl` by default). What matters is that **a copy of it survives whatever you restore**. Adapt these steps to your own backup setup.

**A. You restore only the database; the journal file is untouched**

```bash
# 1. Restore the database backup (your own procedure).
# 2. Bring the requests back from the journal:
php artisan erasure:import storage/erasure/erasure-log.jsonl
# 3. Apply them again to the restored data:
php artisan erasure:replay
```

**B. You restore the database *and* the application files, so the journal goes back in time**

Save the current journal *before* restoring anything, because the restore will overwrite it with an old one:

```bash
cp storage/erasure/erasure-log.jsonl /safe/erasure-log.jsonl     # before the restore
# ... restore the database and the files ...
php artisan erasure:import /safe/erasure-log.jsonl storage/erasure/erasure-log.jsonl
php artisan erasure:replay
```

Import takes any number of sources, in any order, and writes what it learns to the current journal.

**C. The journal is lost**

Import the newest export and any older copy you still have:

```bash
php artisan erasure:import /safe/erasure-requests.jsonl /safe/older-copy.jsonl
php artisan erasure:replay
```

Requests that exist only in lost copies cannot be recovered. That is why you export regularly (see below) and keep the copies somewhere a restore cannot reach.

**After replay**

- The commands exit with an error on conflicts, invalid lines or failed executions. Warnings (an old request with no known final state, an executed-and-cancelled one) do not fail them but are worth reading.
- Pending or failed requests stay in the table (`Lenorix\LaravelDataErasure\Models\ErasureRequest`): `ErasureRequest::query()->whereNull('executed_at')->whereNull('deleted_at')->get()`. Listen to `ErasureFailed` to be told when an execution fails.
- Replay applies the requests with `ErasureExecutionMode::Replay`, so your custom listeners can decide what to repeat (see above).

Rehearse this once on a staging copy before you need it.

### Keep copies outside the reach of a restore

```bash
php artisan erasure:export /safe/erasure-requests.jsonl
php artisan erasure:export erasure/requests.jsonl --disk=s3-backups
```

Run it as part of your backup process. An export imports back as is. The live journal accepts only local paths or `local` disks (it is flushed and appended to on every write); remote copies come from exports.

## Retention

Finished requests are kept for `retention.years` (default **20**) counted from `deleted_at` (cancelled) or `executed_at` (executed). Pending and scheduled requests never expire.

```bash
php artisan erasure:prune --dry-run
php artisan erasure:prune
```

Pruning compacts every journal and then removes the rows. Set the retention to at least the life of your oldest restorable backup plus a margin (for example 5 years of backups + 15 of margin = 20): a purged cancellation could be reactivated by an older journal.

## Things to know

- **Locks:** requests are serialised with Laravel cache locks. Use a cache driver with locks shared by all processes and servers (`database`, `redis`, `memcached`). `file` is valid on one server only; `array` only in tests.
- **Protect the JSONL like the database.** The format has no signature in this version (a reserved optional `hash` field is ignored by readers): whoever can edit it could add erasure requests. Do not mix journals of different environments.
- **Never put personal data in a request.** `record_id`, the column of the `where`, the replacement values and the payload end up in the journal and the table, and the journal is not erased by the request itself. Use only opaque identifiers (a primary key, a ULID), never an email, a name or a phone number. The package cannot check it: it is your application's responsibility. Reusing primary keys can make an old request erase a different record.
- **Your own transactions.** You do not need one around `register()` or `cancel()`. If you use one anyway, on the same connection as the requests table, the journal write waits for its commit and never happens if it rolls back (`$result->journalDeferred` says so). A test suite that wraps each test in a transaction that never commits (`RefreshDatabase`, `DatabaseTransactions`) writes no journal lines in those tests, and on PostgreSQL a failed statement aborts your whole transaction, which is for your code to handle.
- **Best effort, not exactly-once.** A process dying between the database commit and the journal write of a cancellation leaves it only in the database, which is the safe side: it is not executed, and the self-repair completes the journal. Only if you also restore the database from an older backup within those minutes can the cancellation be lost. An erasure can run twice.
- The journal cannot be rescued if every copy is lost, and `fsync` durability depends on your disks and filesystem.
- Generic `delete`/`redact` strategies use the Query Builder on MySQL, MariaDB, PostgreSQL, SQLite and SQL Server. For anything else, or anything beyond a row, use a custom strategy.
- Dates are UTC with second precision. The package never stores the original values of the data it erases.

## Events

`ErasureRegistered`, `ErasureCancelled`, `ErasureRequested`, `ErasureExecuted`, `ErasureFailed`, `ErasureImported`, `ErasureConflictDetected`, `ErasureJournalFailed`, `ErasurePersistenceFailed`, `ErasurePruned`. Use them to replicate requests to an external system.

## Testing

```bash
composer test
composer analyse
composer format
```

## Changelog

See [CHANGELOG](CHANGELOG.md).

## Security Vulnerabilities

Please review [our security policy](../../security/policy).

## Credits

- [Jesus Hernandez](https://github.com/jhg)
- [All Contributors](../../contributors)

## License

Released into the public domain under [The Unlicense](LICENSE.md).
