<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0034: A restore does not bring revoked access back

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0026](0026-restore-into-a-new-database.md)

## Context

A restore swaps the whole database. Tokens, satellites, sessions, links and locked accounts would return in the state of
the backup, undoing every revocation made since.

## Decision

1. The new database is reconciled before the swap, in one transaction. A failure leaves it unused.
2. Always: every session and remember token ends, open invitations, recovery and setup links, confirmations and link
   requests are voided, and waiting or failed mails are deleted.
3. From the database in use, read only: API tokens and satellites that are gone (compared by id and hash) are revoked
   again, accounts locked since are locked, accounts removed since come back locked.
4. Rights taken since the backup are reported, never changed.
5. The last active operator is never locked; restore warns instead.
6. The comparison runs only when the database in use holds the newest log entry of the backup. Otherwise restore goes on
   and says that nothing was compared.
7. Output and log hold ids and names, never tokens, hashes or addresses. The log entry goes into the restored database.
8. `--dry-run` shows the same list and changes nothing. `--after-manual-restore` applies rule 2 after `pg_restore`.

## Rejected alternatives

- Documentation only: a checklist is followed too late, the access is open as soon as the application starts.
- Copying whole tables from the database in use: it would carry over the very data that is being undone.
- Comparing ids only: ids are given out again after a restore.
- Reapplying removed rights: the restore may be the way to undo a mistake.

## Consequences

Everybody signs in again after a restore. Passwords, passkeys, second factors, identities, grants and settings changed
since the backup are not compared.

## Enforced by

`tests/Feature/Console/RestoreReconciliationTest.php`, `scripts/smoke/migrate.sh`.

## Revisit when

Another kind of access is added that outlives a session, or revocations are kept outside the database.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
