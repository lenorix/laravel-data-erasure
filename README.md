# Data erasure for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)
[![Tests](https://github.com/lenorix/laravel-data-erasure/actions/workflows/run-tests.yml/badge.svg)](https://github.com/lenorix/laravel-data-erasure/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/lenorix/laravel-data-erasure.svg?style=flat-square)](https://packagist.org/packages/lenorix/laravel-data-erasure)

Records data-erasure requests, keeps them in two independent places, and **reapplies them after a backup is restored**, so erased data does not come back.

It helps you comply with erasure obligations (GDPR, LGPD, CCPA/CPRA, PIPL, APPI, PDPA…), but it is deliberately neutral: it imposes no legal requirement and gives no legal advice.

**Requirements:** PHP 8.4+ and Laravel 11, 12 or 13.

## The problem

You erase a person's data. Months later you restore a backup that still contains it. Unless something remembers the erasure and applies it again, the data is back.

This package stores every request in:

1. a table, `erasure_requests`, and
2. an append-only **JSONL journal** that lives outside the database.

After a restore you import the journal and **replay** the requests.

## Installation

```bash
composer require lenorix/laravel-data-erasure

php artisan vendor:publish --tag="laravel-data-erasure-migrations"
php artisan migrate

php artisan vendor:publish --tag="laravel-data-erasure-config"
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
        'paths' => [                     // every write goes to every destination
            storage_path('erasure/erasure-log.jsonl'),
            // ['disk' => 'local', 'path' => 'erasure/erasure-log.jsonl'],
        ],
        'fsync' => true,
    ],
    'retention' => [
        'years' => 20,                   // null disables automatic pruning
    ],
];
```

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

`delete()`, `redact()` and `custom()` only choose the strategy. **Nothing is erased until the request is executed.** The default strategy is `custom`, so forgetting to choose one never deletes a row.

`register()` returns a `PersistenceResult`. Writing is best effort: the journal is written first, then the database, and one side failing does not discard the other. Check `$result->degraded()`; it throws `PersistenceFailedException` only if **both** failed. Retry a degraded registration, keeping its ULID, with `LaravelDataErasure::persist($result->record)`.

Cancel a request that has not been executed yet:

```php
LaravelDataErasure::cancel($requestId);   // or $request->delete()
```

A cancellation is final: there is no `restore()`. To erase again, register a new request.

## Executing requests

```bash
php artisan erasure:process      # executes pending requests whose effective date has arrived
```

```php
Schedule::command('erasure:process')->everyMinute()->withoutOverlapping();
Schedule::command('erasure:prune')->daily()->withoutOverlapping();
```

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
- In replay, `$event->mode` is `ErasureExecutionMode::Replay`. External services (Stripe, CRM…) are not restored by your backup, so decide there whether to repeat their calls.

## Recovering after a restore

```bash
# 1. Restore your database backup, then bring the requests back
php artisan erasure:import /safe/erasure-log.jsonl /safe/older-log.jsonl

# 2. Import does NOT erase anything. Replay is mandatory:
php artisan erasure:replay
php artisan erasure:replay --connection=mysql      # only data of one connection
php artisan erasure:replay --since=2026-12-01      # only requests not executed or executed since the backup date
```

- Import reconciles any number of sources with the table: it never deletes requests, never reactivates a cancelled one, never lowers `executed_at`, and gives the same result in any order. New information is also written to your current journal.
- If two representations of the same ULID disagree on what the request is (record, strategy, payload, effective date…), they are **not merged**: the command reports the conflict and exits with an error.
- A request executed in one source and cancelled in another stays cancelled, keeps both dates and only produces a warning.
- Replay ignores `executed_at`, because a restored backup proves nothing about the data. It still respects cancellations and effective dates.

Exit codes: errors (conflicts, invalid lines, failures) make the command fail; warnings do not.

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
- **Identifiers are personal data.** Record ids can still identify a person. Reusing primary keys can make an old request erase a different record.
- **Best effort, not exactly-once.** A process dying between the journal write and the database write leaves a cancellation only in the journal until the next import. An erasure can run twice.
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
