<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0028: `migrate` waits for the database and starts over only before the first migration

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0026](0026-restore-into-a-new-database.md)

## Context

A restart of all containers at once does not keep the order of `depends_on`, so `migrate` ran before PostgreSQL
answered and failed with a lost connection (#33).

## Decision

1. `migrate`, `restore` and the start of the web process wait for the database server, at most 60 seconds per wait
   (`--database-timeout` for the first two). One try to reach the server ends after 8 seconds, also when it connects
   and then stays silent, so a wait can overrun its limit by that much.
2. Waited out are: the host name not resolving yet, a server starting up or shutting down, refused or timed out
   connections, a server that does not answer, no free connection, a lost connection. They are told by the SQLSTATE or the English message. Anything
   else, a wrong password, a missing database or permission and every unknown cause, ends the run at once. Messages are
   fixed phrases; of the driver only the SQLSTATE is passed on.
3. `migrate` starts over when the connection or the lock is lost before a migration has begun, three attempts in all.
   Once one has begun, nothing is tried again.
4. No migration starts without the lock.
5. A backup counts only when the session that took the lock still holds it after the dump. Until then the file is
   `.partial`, which neither `restore` nor the rotation sees; without the lock it is discarded.
6. An attempt that starts over dumps again. Once the new backup counts, it replaces the one this run wrote before,
   unless the applied migrations differ; backups of other runs are pruned only after a successful migration, as before.

## Rejected alternatives

- Reusing the earlier dump: without the lock another run or a restore may have changed the data.
- Keeping every dump of a run: repeated attempts push older backups out of the kept set.
- Retrying any failure, or retrying a failed migration: faults would be hidden and migrations might run twice.
- Relying on `depends_on` alone: a restart of the stack or host does not apply it.

## Consequences

A run can take up to three waits and three dumps. Translated server messages or a pooler with messages of its own are
not recognised and end the run at once.

## Enforced by

`tests/Feature/Console/DatabaseWaitTest.php`, `tests/Unit/Database/DatabaseFailureTest.php`, `scripts/smoke/migrate.sh`.

## Revisit when

The database is reached through a pooler, moves to a managed service, or a recovery takes longer than the limit.

## References

- Issue [#33](https://github.com/strausmann/tesserarr/issues/33), pull request
  [#318](https://github.com/strausmann/tesserarr/pull/318)
