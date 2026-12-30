<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0021: The audit retention prune, the one exception to the append-only log

- **Status:** accepted
- **Date:** 2026-12-23
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0009](0009-two-separate-log-streams.md), [ADR-0026](0026-restore-into-a-new-database.md)

## Context

The audit log is append-only by trigger (ADR-0009), but the setting `audit.retention_days` needs something that deletes
old entries. The exception must not weaken what the trigger protects: nobody rewrites history, and a mistaken query
never deletes recent entries.

## Decision

1. The database decides, not the application. The trigger refuses `UPDATE` and `TRUNCATE` without exception, and a
   `DELETE` unless the transaction names a cutoff, the row is older than that cutoff, and the cutoff itself is at least
   29 days in the past: the smallest retention the setting allows (30 days) less one day of tolerance, so a clock that
   differs by seconds or a time zone with a clock change never turns the 30-day case into an error. A plain `DELETE`
   stays refused.
2. The application opens the exception only through `audit_entries_prune(cutoff, block)`: it names the cutoff for its
   own transaction, deletes one block of the oldest entries with `SKIP LOCKED`, closes the exception again and returns
   the count. It refuses a cutoff closer than 29 days and a block outside 1 to 10000. Both functions pin their
   `search_path` to `pg_catalog` and name the table with its schema, so a schema of the caller cannot shadow `now()` or
   an operator and move the floor.
3. The period is the setting in force: the environment variable `TESSERARR_AUDIT_RETENTION_DAYS` wins over the stored
   value; empty means not set. Valid is a whole number of days from 30 to 3650. A set but invalid value (0, text, out
   of range) is never replaced by the default: the run deletes nothing, exits with an error and says why. There is no
   value for "keep forever" and none for "delete all"; the longest period is 3650 days.
4. `tesserarr:audit:prune [--dry-run]` runs daily on the central instance (not overlapping). "Older than" is strict:
   an entry exactly at the edge stays. Blocks of 1000 entries, at most 500 per run; the rest waits for the next run.
   Should the database still refuse the cutoff as too recent (clocks far apart), the run says so and fails.
5. Each block that deleted something writes one entry `audit.prune` (count of the block, edge, period; no content) in the
   same transaction as the block: no deletion without its entry, and an entry that cannot be written takes the block
   back. A block that deleted nothing writes nothing. A normal day is one entry; a large backlog writes up to 500.

## Rejected alternatives

- Disabling the trigger during the prune: needs table ownership and opens a window for every concurrent writer.
- A DELETE exception without a floor in the database: one wrong value in the application would delete everything.
- A value that switches pruning off: an unclear value would then mean "keep" and "delete" depending on the reader.

## Consequences

The remaining boundary: whoever holds the database connection of the application can call the function or set the
cutoff setting itself. The database limits what that reaches (entries older than the cutoff, never younger than 29
days, never `UPDATE` or `TRUNCATE`), but it does not stop the connection from using the exception. The table owner can
drop the triggers anyway. A source test keeps the application code that mentions the function to the one class. Closing
the gap fully needs a separate database role for migrations and one without rights on the function (revisit below).

## Enforced by

`tests/Feature/Audit/RetentionPruneTest.php` (period, edge, override, invalid values, floor, forged setting, source
guard), `tests/Feature/Database/AuditPruneMigrationTest.php` (forward and back), `tests/Concurrency/AuditPruneConcurrencyTest.php`
(parallel runs, an entry written during a run), `tests/Feature/Console/AuditPruneCommandTest.php`.

## Revisit when

The database gets separate roles for migrating and running, or the log gets a second retention class (for example by
action).

## References

- Issue [#173](https://github.com/strausmann/tesserarr/issues/173)
