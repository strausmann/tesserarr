<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0026: A restore swaps in a new database; backups of a half upgrade are marked

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0021](0021-audit-retention-prune-as-the-one-exception-to-append-only.md)

## Context

Migrations only go forward, so the way back after a failed or unwanted upgrade is a restore of the backup from before
it (#12). A restore typed as `dropdb` and `pg_restore` loses the data on a wrong file name or a damaged file, and
repeated upgrade attempts wrote backups of a half migrated database that pushed the good one out.

## Decision

1. `tesserarr:restore` verifies the file, loads it into a **new** database and renames it into place only after
   success. Both renames run in one transaction. The database in use is kept as `<name>_before_<time>` and is never
   dropped by Tesserarr.
2. `migrate` and `restore` exclude each other with an advisory lock in the `postgres` maintenance database. A restore
   closes the database for new connections before it loads and refuses while a session is open.
3. An interrupted restore leaves a `<name>_restore_<time>` copy and possibly a closed database. The next `migrate` or
   `restore` opens it and names the copy; the copy is removed only with `--remove-leftovers`.
4. A backup written while an earlier upgrade stopped half way ends in `-mid-upgrade`. Only the newest of these is
   kept, and it never pushes a complete backup out of the kept set.
5. The remembered upgrade is forgotten by every run that ends with nothing left to migrate. When Tesserarr was in use
   since the remembered backup, that backup is no longer recommended without saying what it would lose, and the new one
   counts as complete.
6. The output of `pg_restore` reaches the console only as its error lines, without quoted values and connection data,
   and never the log.

## Rejected alternatives

- A documented sequence of `dropdb`, `createdb` and `pg_restore`: one typo destroys the database.
- Restoring over the database in use (`pg_restore --clean`): a failure leaves a mix of both states.
- One rotation for all backups: repeated attempts evict the only complete backup.
- Two separate renames with a way back in code: a killed process leaves no database of the expected name.
- Ending other sessions before the swap: what they wrote during the load would be lost without a word.

## Consequences

A restore needs room for a second database, and the kept one has to be removed by hand. Everything written after the
backup, audit log entries included, is only in the kept database. The database role needs the maintenance database.

## Enforced by

`tests/Feature/Console/RestoreCommandTest.php`, `tests/Unit/Database/PgRestoreTest.php`,
`tests/Feature/Console/MigrateCommandTest.php`, `scripts/smoke/migrate.sh`.

## Revisit when

Backups become larger than the free room for a second database, or the database moves to a managed service without the
right to create and rename databases.

## References

- Issue [#12](https://github.com/strausmann/tesserarr/issues/12), pull request
  [#301](https://github.com/strausmann/tesserarr/pull/301)
