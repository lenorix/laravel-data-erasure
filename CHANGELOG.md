# Changelog

All notable changes to `laravel-data-erasure` are documented here.

## 0.2.0 - 2026-12-17

- **Behaviour change:** the operations of a batch now run in order, and one does not run while an earlier one of its batch is not executed. A failure, a lock held by another process or an execution that could not be recorded holds the rest of the batch until the next run, which tries that operation first. Before, the others still ran. `ExecutionSummary` has a new `waiting` count and `erasure:process` names the operation that holds each batch back.
- `erasure:process` prints how many operations are waiting for an earlier one of their batch, and warns, naming the operation that holds each batch back. Waiting does not change the exit code: the operation that failed already does.
- A batch held back by an operation that keeps failing cannot be cancelled once its cancellation margin has passed, so the way out is to fix the cause. A missing earlier operation (after a partial import or repair) cannot be detected, because a batch stores no size, and with `erasure:replay --connection` a sibling of another connection is outside the filter. Both are documented in the README.
- README and the Laravel Boost skill describe the rule; the README no longer names a specific payment provider in its example.

## 0.1.1 - 2026-12-17

- README: the installation steps now use the real publish tags, `data-erasure-migrations` and `data-erasure-config` (the documented `laravel-data-erasure-*` tags published nothing). The README is also reorganised: self-repair sits next to the executor, and the import lock next to recovery.
- A strategy class that the container resolves but that is not a `Strategy` now fails with `UnsupportedStrategyException`.
- PHPStan runs at level 10, the highest.

## 0.1.0 - 2026-12-17

First version:

- `erasure_requests` table and JSONL journal (one local file).
- Registration API (`model`, `table`, `container`) with `delete`, `redact` and `custom` strategies, best-effort persistence and cancellation.
- Execution (`erasure:process`) and replay (`erasure:replay`) with a confirmation contract for custom listeners.
- Import and export of JSONL with a commutative, associative and idempotent merge rule.
- Batches (`LaravelDataErasure::batch()`): several operations as one erasure, with progress (`executed` of `total`), all-or-nothing cancellation and pruning as a unit.
- Retention, journal compaction and `erasure:prune`.
- Cancellation writes the database first and the journal after the commit, and needs the database: it throws, writing nothing, when the database fails.
- `execution.lock_seconds` (default 120): how long a request stays locked while it is executed; an execution that finishes after a cancellation slipped in is recorded next to it, with a warning.
- Self-repair: `erasure:process` completes the side (database or journal) that a degraded write left without a request, looking only at recent changes.
- Laravel Boost guideline and skill (`resources/boost`) for the applications that use the package.
