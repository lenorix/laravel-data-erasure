# Changelog

All notable changes to `laravel-data-erasure` are documented here.

## Unreleased

First version:

- `erasure_requests` table and JSONL journal (one or several local destinations).
- Registration API (`model`, `table`, `collection`, `container`) with `delete`, `redact` and `custom` strategies, best-effort persistence and cancellation.
- Execution (`erasure:process`) and replay (`erasure:replay`) with a confirmation contract for custom listeners.
- Import and export of JSONL with a commutative, associative and idempotent merge rule.
- Retention, journal compaction and `erasure:prune`.
