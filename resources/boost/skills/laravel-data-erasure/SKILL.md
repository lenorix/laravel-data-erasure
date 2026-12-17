---
name: laravel-data-erasure
description: Register, cancel, batch and execute data-erasure requests with Laravel Data Erasure (GDPR/LGPD right to erasure), write custom erasure listeners, and recover erased data after a backup restore with erasure:import and erasure:replay. Use when erasing or anonymising a user's or contact's data, or when restoring a database backup.
---

# Laravel Data Erasure

Use the `LaravelDataErasure` facade. Nothing is erased when you register: the scheduler executes the request once its effective date arrives (7 days after registration by default, the window to cancel it; `effectiveAt(now())` erases at the next run).

## Rules that matter most

- **Never put personal data in a request.** Not in `whereKey()`, not in `redact()` values, not in a payload. Use opaque identifiers such as a primary key. The package does not and cannot validate this.
- Requests are written only through the facade. Never insert into or update `erasure_requests`, and never call `forceDelete()` on it.
- Keep the journal file (`data-erasure.journal.path`) where a restore cannot overwrite it, and keep exported copies elsewhere.

## Setup

Run these from the scheduler, and use a cache driver with locks (database, redis or memcached):

```php
Schedule::command('erasure:process')->everyMinute()->withoutOverlapping();
Schedule::command('erasure:prune')->daily()->withoutOverlapping();
```

## Register a request

```php
use Lenorix\LaravelDataErasure\Facades\LaravelDataErasure;

LaravelDataErasure::model($user)->delete()->register();                 // delete the row
LaravelDataErasure::model($user)->redact(['bio' => null])->register();  // overwrite columns with non-personal values
LaravelDataErasure::model($contact)->custom()->register();              // your own listener decides
LaravelDataErasure::table('orders')->whereKey($userId, 'user_id')->delete()->register();  // many rows by another column
LaravelDataErasure::container('contacts')->connection('mongodb')->whereKey($id)->delete()->register();
LaravelDataErasure::model($user)->delete()->effectiveAt(now()->addDays(30))->register();
```

`delete()` and `redact()` act on one table by key. For anything wider, use `custom()`. `register()` returns a `PersistenceResult`: `degraded()` means the journal or the database failed but the request exists; the package repairs it by itself at the next `erasure:process`. It throws `PersistenceFailedException` only if both failed.

## Cancel

```php
LaravelDataErasure::cancel($requestId);   // or $request->delete()
```

A cancellation is final and idempotent, and impossible once executed. It writes the database first; if the database fails it throws and writes nothing. Inside your own database transaction it only takes effect when that transaction commits.

## Several tables as one request (batch)

```php
$result = LaravelDataErasure::batch()
    ->add(fn ($e) => $e->table('orders')->whereKey($userId, 'user_id')->delete())
    ->add(fn ($e) => $e->table('profiles')->whereKey($userId, 'user_id')->redact(['bio' => null]))
    ->register();

LaravelDataErasure::batch($result->id)->status()->progress();   // "1/2"
LaravelDataErasure::batch($result->id)->cancel();               // whole batch or nothing
```

Operations run in the order they were added, and an operation does not run while an earlier one of its batch is not executed: put a step first when a later one depends on it (for example an external service before the local row that identifies the person there). A failing operation holds the rest of its batch until it is fixed. A batch shares one effective date, cannot be edited once registered, cannot be cancelled once any operation executed or `batches.cancel_margin_seconds` before its date, and a single operation of it cannot be cancelled alone.

## Custom strategy

```php
use Lenorix\LaravelDataErasure\Events\ErasureRequested;

Event::listen(function (ErasureRequested $event) {
    if (! $event->isModel(Contact::class)) {
        return;                    // not mine: just return, never `return false`
    }

    // erase or anonymise the contact, files, search index, CRM...

    $event->confirm();             // without a confirmation the request stays pending
});
```

A request is executed only if at least one listener confirmed and none threw; otherwise it stays pending and `ErasureFailed` is emitted. Listeners run synchronously. Strategies must be idempotent, because replay applies requests again (`$event->isReplay()`). External services are not restored by a backup: decide in the listener whether to repeat their calls in replay. If a listener can run longer than `data-erasure.execution.lock_seconds` (120), raise it.

## Recover after restoring a backup

```bash
php artisan erasure:import /safe/erasure-log.jsonl storage/erasure/erasure-log.jsonl
php artisan erasure:replay
```

`erasure:import` brings requests back from any number of journals and exports and **erases nothing**; `erasure:replay` then reapplies them to the restored data and is mandatory. Run replay without filters unless you are sure: `--since` and `--connection` are optimizations. If the journal goes back in time with the restore, save the current journal before restoring. Export regularly with `erasure:export` and keep copies a restore cannot reach. While an import runs, `erasure:process` and `erasure:prune` pause; `erasure:import-unlock` releases the lock of an import that was killed.

## Mistakes to avoid

- Forgetting the scheduler: nothing is ever executed.
- A `custom` strategy without a listener that calls `confirm()`.
- Assuming a registered request already erased something.
- Restoring a backup and letting the scheduler run before `erasure:import`.
