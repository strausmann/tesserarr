<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0071: Removing an account and operator changes, with switched-off ways and restores

- **Status:** proposed
- **Date:** 2027-01-02
- **Deciders:** maintainer
- **Applies to:** `app/Identity/`, removing accounts, operator changes to sign-in methods
- **Supersedes:** none
- **Supersedes on acceptance:** [ADR-0025](0025-removing-an-account-and-operator-changes.md)
- **Superseded by:** none
- **Related:** [ADR-0021](0021-audit-retention-prune-as-the-one-exception-to-append-only.md),
  [ADR-0034](0034-a-restore-does-not-bring-access-back.md),
  [ADR-0037](0037-a-recovery-switches-off-the-other-ways-to-sign-in.md),
  [ADR-0068](0068-sign-in-methods-second-factors-and-fresh-proofs.md)

## Context

An account may not remove its own last working way to sign in, and an operator change must not take that way away from
others (#222, ADR-0022). Accounts can now be removed (#284), which ADR-0022 named as its point to be revisited. A
removal has to say what goes, what stays and how the log names somebody who no longer exists.

## Decision

### Operator changes to sign-in methods (carried over from ADR-0022)

1. Four operator changes are refused while any account would lose its last usable way to sign in: deleting an OIDC
   provider, switching an OIDC provider off, switching Plex off, switching the header sign-in off. Enabling is never
   refused. Other edits of a provider (name, order, scopes) are not.
2. "Usable" has one definition: `LoginMethodGuard::methods()`: a set password and a passkey, each while the method is
   on, and an identity at an enabled provider, Plex or header sign-in. A way a recovery switched off is none (ADR-0037),
   and an identity that waits for an own factor the account does not have is none. The new way of a recovery that still
   waits for the second factor counts only where the account has no other way that is not switched off. The rows of the
   method `password` and `passkey` (provider `local`, made when an invitation is redeemed) are no way in; the password
   and the passkeys are counted once. The operator rule counts the same, set-based, and a test holds the two against
   each other.
3. An account is affected when it holds a usable identity of the method, is not locked, and has no usable way after the
   change. An account with no usable way before loses nothing and is not counted.
4. **Locked accounts do not count.** A locked account cannot sign in whatever happens; unlocking is an operator act,
   with the recovery invitation as the remedy where no way is left. Counting them would block removing a provider that a
   locked account depends on, because a locked account cannot redeem an invitation and so gets no other way.
5. The refusal answers 422, names the number of accounts (`affected`, never the accounts) and is written to the audit log
   as denied with that number. Web: an error on the field of the change. API style: `{"error": "login_method_in_use",
   "message", "affected"}`.
6. One lock serialises everything: the transaction lock `LoginMethodGuard::GLOBAL_LOCK`. The operator takes it
   exclusively after the change and reads and counts the accounts only then. A self-service removal of a method (after
   its change, before the lock of its account), the creation of a Plex or header identity (a redemption), a redemption
   with a password or a passkey and a link take it shared; all but the removal check again, under it, that the method is
   on and refuse when it is not. So an account made or linked while the method is on is either counted by the operator or
   finds the method off. OIDC needs none of this:
   its identities are serialised by the row of the provider, which the operator holds before the check. Order
   everywhere: change, lock of the guard, count. A link locks the row of the account before it takes the guard: an
   operator who writes a setting holds a key-share lock on their own row (the foreign key `updated_by`) and waits for
   the guard exclusively, so nothing may hold the guard shared while it waits for a row.
7. A removal of a method that does not lower the count of usable ways is allowed, so an account with no usable way can
   still drop a dead entry (an identity of a provider that is switched off). Removing the last usable way stays
   refused. Rejecting the new way of a recovery is stricter: one usable way has to stay (ADR-0037).
8. Exempt, on purpose: the factor reset (`FactorReset`). It deletes passkeys, which are a way to sign in, but issues
   the account a recovery invitation in the same transaction; the account has a way back for as long as that
   invitation is valid. A restore is not bound by rules 1 to 7: it switches off again what was switched off or removed
   since the backup (ADR-0034). A method or provider stays on where switching off exactly that one would take the last
   way an operator had to sign in; a way a recovery had switched off stays off regardless. No command-line path removes
   a method of an account (`tesserarr:settings:set` handles the general settings of the registry only, not the `login.*`
   switches; locking an account is reversible).
9. Not covered, because the settings do not show it: a wrong client secret, scopes or issuer of a provider (issuer and
   client ID are locked while identities exist), the environment variables of the header sign-in (secret, proxies,
   subject header), `TESSERARR_PASSKEY_RP_ID` and a changed `APP_URL`. Passkey and password have no switch in the
   interface in this version. On the command line `tesserarr:invite:recovery --enable-password` and `--enable-passkey`
   switch them on, and a restore can switch them off (rule 8).

### Removing an account

10. An operator with `users.manage` removes an account after a fresh confirmation. Refused: the own account, the last
    active operator, an account holding a permission the actor lacks, and an actor who lost that right meanwhile. A
    refusal for missing rights or for the last operator is logged as denied.
11. The row in `users` is deleted, not anonymised. Its sessions and API tokens, role, sign-in methods, recovery codes,
    address claims, individual grants, visits and recovery invitations go with it, as does every queued or failed mail
    for it or to one of its addresses. A mail held by a worker for a removed account is dropped, and no failure text with
    an address is stored.
12. Open invitations it issued are revoked, one log entry each; the question before the removal names their number. The
    invitation it came from keeps its row without note, address of origin and reservation.
13. The log keeps its entries (ADR-0021). The `user.removed` entry carries the username; the log names the account
    "name (removed)" from it, and offers it as a filter. No e-mail address of the account stays in the running database;
    a backup taken before still holds the account. A restore that compares with the database in use locks an account
    removed since (ADR-0034); only a last operator stays open. With `--without-comparison`, or after `pg_restore`, the
    account comes back with its access.
14. Access ends at once: sessions and tokens are gone. The WebSocket side of this also holds for a lock, a factor
    reset, a role change and a role that loses a permission or is deleted. The channel authorisation carries the
    account id and its sign-in epoch in `channel_data`, and three things act on it:
    - The change closes the open connections of the account. That is the fast way; one change of many accounts waits no
      longer than for one such call.
    - The WebSocket server checks its own sockets every 30 seconds (`SocketSweep`, one question for all accounts) and
      closes a socket whose account is gone, locked, signed out since (the epoch) or may no longer have one of its
      channels. So access ends within about 30 seconds even when the closing call did not arrive. A database that does
      not answer disconnects nobody at once; the first check two minutes or more after the last answered one closes
      every socket (at the latest about two and a half minutes after the database stopped answering).
    - Every read of that process ends: it runs in a child process on a connection of its own (`LiveDatabase`), which the
      server kills after 3 seconds. libpq has no timeout of its own for a server that stops answering, and one event
      loop serves every socket. So a locked table or a hung database delays messages by seconds, not without end; a new
      subscription is refused meanwhile. A restart signal (`reverb:restart`) that cannot be read does not stop the
      server, with whichever cache it is kept in.
    - The server asks again when a channel is subscribed (`CheckedSubscriptions`), because the signature has no expiry.
      A signature given to a session that has since signed out stays redeemable while the account may have the channel:
      logging out ends one session, not the access of the account.

    The server subscribes the private channels of the application only, and one socket belongs to one account: a channel
    nobody signed could name somebody else and hide the socket from the closing. Messages of clients are not passed on.
    No queue worker is involved.
15. Lock order: the invitation rows the removal changes, then the accounts in id order, then the role rows, then the
    operator lock of `RoleGuard` after the change. That is the order of a redemption. The login-method guard (rule 6) is
    **not** taken: a removal takes no way to sign in from an account that stays, and holding the guard while waiting for
    rows would break rule 6. Revoking an invitation takes its row before the accounts, for the same reason.

## Rejected alternatives

- Warning only, then applying (operator changes): the lockout is exactly what the operator did not intend.
- Counting locked accounts: blocks removing a provider for as long as a locked account depends on it, see 4.
- A second "usable" definition in the controllers: it would drift from the account's own rule.
- A lock per account in the operator check: queries and locks that grow with the accounts (about 18 000 queries for
  1500 accounts, measured; `max_locks_per_transaction` is a limit of its own). With the single lock the accounts are
  counted in one query per thousand.
- A force flag for the operator: the remedy (recovery invitation, or a method for the account) exists and is cheap.
- Anonymising the row instead of deleting it: it would keep a key, a role and references that nobody may use.
- Keeping the username only in the accounts table as a tombstone: a second table for one label the log can carry.

## Consequences

An operator's change waits for the self-service changes and redemptions that hold the guard shared, and they wait for
it: short, since each holds it only until its commit. A locked account that is unlocked later may have no way in; it
needs a recovery invitation. Log entries of an account that was removed keep the address of origin of its redemption
until the retention removes them. The refusal to remove the own account leaves no log entry.

## Enforced by

`tests/Feature/Admin/OperatorLockoutGuardTest.php` (each path, the count, the usable definition, locked and
already-unusable accounts, dead entries, JSON shape, audit), `tests/Feature/Admin/MethodRedemptionLockTest.php` (each
side takes the lock in its mode), `tests/Concurrency/OperatorLockoutRaceTest.php` (two operators, an operator against
the account's passkey removal, unlink and link, a Plex redemption, with the deadlock counter),
`tests/Feature/Auth/FirstPasskeyTest.php` (accounts made by a real redemption) (rules 1 to 9);
`tests/Feature/Accounts/DisabledSignInsTest.php` (switched-off and unproven ways, rules 2 and 7);
`tests/Feature/Console/RestoreReconciliationTest.php` (rules 8 and 13);
`tests/Feature/Admin/RemoveUserTest.php`, `tests/Feature/Admin/RemoveUserMailTest.php`,
`tests/Feature/Admin/RemoveUserLiveTest.php`, `tests/Concurrency/RemoveAccountRaceTest.php`,
`tests/Concurrency/LiveRevocationTest.php`, `tests/Feature/Broadcasting/CheckedSubscriptionsTest.php`,
`tests/Feature/Broadcasting/LiveDatabaseTest.php` (rules 10 to 15).

## Revisit when

A command-line path appears that removes a method or an account, a table that names an account is added without a rule
in 11, the queue moves off the database, or the number of accounts makes the single lock a problem.

## References

- Issues [#222](https://github.com/strausmann/tesserarr/issues/222),
  [#284](https://github.com/strausmann/tesserarr/issues/284)
