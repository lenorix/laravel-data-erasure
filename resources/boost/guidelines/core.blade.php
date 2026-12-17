## Laravel Data Erasure

Records data-erasure requests (GDPR, LGPD, CCPA and similar), executes them from the scheduler, and **replays** them after a backup restore so erased data does not come back. Requests live in the `erasure_requests` table and in an independent JSONL journal. Use the `laravel-data-erasure` skill for how to register, cancel, batch and recover.

- **Never put personal data in a request**: not in `whereKey()`, `redact()` values, a payload or a batch. Use opaque identifiers (a primary key). The package cannot check this.
- Nothing is erased when you register. A request becomes effective after `data-erasure.defaults.effective_delay_days` (7), or at `effectiveAt()`. **The scheduler must run** `erasure:process` every minute and `erasure:prune` daily, and the cache must support locks (database, redis, memcached).
- Register through `LaravelDataErasure`, never by writing to the `erasure_requests` table or its model: executions, cancellations and `forceDelete()` are reserved for the package.
- `register()` may return a degraded result (one of journal or database failed); the package repairs it by itself. `cancel()` and `batch($id)->cancel()` throw when the database fails and write nothing.
- A `custom` strategy does nothing unless a listener of `ErasureRequested` calls `confirm()`. Never `return false` from such a listener. Strategies must be idempotent.
- After restoring a backup: `erasure:import` first, then `erasure:replay`. Import never erases anything; keep the journal where a restore cannot overwrite it.
