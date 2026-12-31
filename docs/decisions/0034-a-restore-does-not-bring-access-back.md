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

A restore swaps the whole database. Tokens, satellites, sessions, links, locked accounts and switched-off sign-in ways
would return in the state of the backup, undoing every revocation made since.

## Decision

1. The new database is reconciled before the swap, in one transaction. A failure leaves it unused.
2. Always: every session and remember token ends, whatever the session store (every sign-in epoch is set above any
   number a session can carry), open invitations, recovery and setup links, confirmations and link requests are voided,
   and waiting or failed mails are deleted.
3. The database in use is only read, in full, before the backup is loaded. A connection lost while reading stops the run.
4. What the backup holds and the database in use does not is treated as revoked or removed: API tokens and satellites
   are revoked again (tokens compared by id and hash), accounts removed or locked since are locked. Sign-in methods and
   providers switched off or removed since, and providers whose issuer changed since, are switched off; the output says
   which of the three it was.
5. When every active operator would be locked, exactly one stays open and is named: first one who can sign in with what
   is on today, else one a way has to stay on for; then one that still exists, seen last. Who can sign in is judged on
   the restored database after the ways a recovery switched off are off again (ADR-0037). A method or provider stays on,
   with a warning, only when switching off exactly that one would leave no operator who can sign in. Where no operator
   can sign in afterwards, the command that lets one in is named.
6. A database that cannot be compared (no accounts, unreadable, another installation) is refused unless
   `--without-comparison` is given. Installations are told apart by a number in `instance_identity`, never by entries
   that retention deletes. A backup without a number is compared, unless it shares no account, token or satellite with
   the database in use; then it counts as not comparable.
7. Ways in of an existing account (passkeys, second factors, identities, password, recovery codes), second factors set
   up since that are gone, access rules, rights and loosened second factor rules are reported per account, never changed.
8. The output names things, never tokens, hashes or addresses of accounts. The log entry of the restore holds numbers,
   fixed words and the file name of the backup, never a provider name. Suggested commands are built from fixed words and
   numbers. The log entry goes into the restored database.
9. `--dry-run` shows the same list and changes nothing. `--after-manual-restore` applies rule 2 after `pg_restore`.
10. A PGP key of the backup stays only when today's is the same. Where the same account holds another one today, today's
    is taken over and checked again; where that one cannot be taken over, no mail goes to the account unencrypted until
    it stores a key, whatever `mail.without_key` says, or until its owner goes on without one (a fresh confirmation,
    logged; offered only where mail without a key is sent at all). The owner and the Users page see the hold. A key the owner removed stays
    removed. The key of an account removed since does not come back either, and mail to it is held back the same way.
    When mail without a key is withheld today, it stays withheld.
11. Without a comparison (`--without-comparison`, `--after-manual-restore`) the keys of the backup apply. Each is marked
    as not checked, and the output counts the accounts with and without a key and names `mail.without_key`.

12. A confirmed account address of the backup stays only when the same account has the same one today. Where it has
    another one today, today's is taken over; where it has none (removed, released, or the account removed since), it
    has none. An address that cannot be compared or read (also any without a comparison) is not confirmed any more. The
    output names these accounts, never an address. So no link and no automatic assignment uses a former address.

## Rejected alternatives

- Documentation only: a checklist is followed too late, the access is open as soon as the application starts.
- Copying whole tables from the database in use: it would carry over the very data that is being undone.
- Comparing ids only: ids are given out again after a restore.
- Skipping the comparison for a database with another history: restoring twice would switch it off.
- Reapplying removed rights or credentials: the restore may be the way to undo a mistake.

## Consequences

Everybody signs in again after a restore. After restoring an older backup first, restoring a newer one treats what was
created in between as revoked. Share settings, connections, mail and general settings are not compared, apart from the
setting of rule 10.

## Enforced by

`tests/Feature/Console/RestoreReconciliationTest.php`, `scripts/smoke/migrate.sh`.

## Revisit when

Another kind of access is added that outlives a session, or revocations are kept outside the database.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
- Pull request [#323](https://github.com/strausmann/tesserarr/pull/323)
