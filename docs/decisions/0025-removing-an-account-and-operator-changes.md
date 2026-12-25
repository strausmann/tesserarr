<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0025: Removing an account, and operator changes never lock an account out

- **Status:** accepted
- **Date:** 2026-12-25
- **Supersedes:** [ADR-0022](0022-operator-changes-never-lock-an-account-out.md)
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0015](0015-login-methods-and-upstream-mfa-trust.md),
  [ADR-0021](0021-audit-retention-prune-as-the-one-exception-to-append-only.md)

## Context

An account may not remove its own last working way to sign in, and an operator change must not take that way away from
others (#222, ADR-0022). Accounts can now be removed (#284), which ADR-0022 named as its point to be revisited. A
removal has to say what goes, what stays and how the log names somebody who no longer exists.

## Decision

### Operator changes to sign-in methods (carried over from ADR-0022)

1. Four operator changes are refused while any account would lose its last usable way to sign in: deleting an OIDC
   provider, switching an OIDC provider off, switching Plex off, switching the header sign-in off. Enabling is never
   refused. Other edits of a provider (name, order, scopes) are not.
2. "Usable" has one definition: `LoginMethodGuard::methods()`: a set password, a passkey while passkeys are on, and an
   identity at an enabled provider, Plex or header sign-in. The rows of the method `password` and `passkey` (provider
   `local`) are no way in; the password and the passkeys are counted once. The operator rule counts the same, set-based,
   and a test holds the two against each other.
3. An account is affected when it holds a usable identity of the method, is not locked, and has no usable way after the
   change. An account with no usable way before loses nothing and is not counted.
4. **Locked accounts do not count.** A locked account cannot sign in whatever happens; unlocking is an operator act with
   the recovery invitation as the remedy. Counting them would block removing any provider for good, because a locked
   account cannot be sent an invitation and nothing but an operator's removal would clear it.
5. The refusal answers 422, names the number of accounts (`affected`, never the accounts) and is written to the audit log
   as denied with that number. Web: an error on the field of the change. API style: `{"error": "login_method_in_use",
   "message", "affected"}`.
6. One lock serialises everything: the transaction lock `LoginMethodGuard::GLOBAL_LOCK`. The operator takes it
   exclusively after the change and reads and counts the accounts only then. A self-service removal of a method (after
   its change, before the lock of its account), the creation of a Plex or header identity and a link take it shared; the
   latter two check again, under it, that the method is on and refuse when it is not. OIDC needs none of this: its identities are serialised by the
   row of the provider, which the operator holds before the check. Order everywhere: change, lock of the guard, count. A link locks the row of the account before it
   takes the guard: an operator who writes a setting holds a key-share lock on their own row and waits for the guard
   exclusively, so nothing may hold the guard shared while it waits for a row.
7. A removal of a method that does not lower the count of usable ways is allowed, so an account with no usable way can
   still drop a dead entry. Removing the last usable way stays refused.
8. Exempt, on purpose: the factor reset (`FactorReset`). It deletes passkeys but issues a recovery invitation in the same
   transaction, so the account has a way back while that invitation is valid. No command-line path removes a method or switches one off (`tesserarr:settings:set` does not handle the
   `login.*` switches; locking an account is reversible), so no emergency exception exists.
9. Not covered, because the settings do not show it: a wrong client secret, scopes or issuer of a provider (issuer and
   client ID are locked while identities exist), the environment variables of the header sign-in,
   `TESSERARR_PASSKEY_RP_ID` and a changed `APP_URL`. Passkey and password have no switch in this version.

### Removing an account

10. An operator with `users.manage` removes an account after a fresh confirmation. Refused: the own account, the last
    active operator, an account holding a permission the actor lacks, and an actor who lost that right meanwhile. A
    refusal is logged as denied.
11. The row in `users` is deleted, not anonymised. Its sessions and API tokens, role, sign-in methods, recovery codes,
    address claims, individual grants, visits and recovery invitations go with it, as does every queued or failed mail
    for it or to one of its addresses. A mail held by a worker for a removed account is dropped, and no failure text with
    an address is stored.
12. Open invitations it issued are revoked, one log entry each; the question before the removal names their number. The
    invitation it came from keeps its row without note, address of origin and reservation.
13. The log keeps its entries (ADR-0021). The `user.removed` entry carries the username; the log names the account
    "name (removed)" from it. No e-mail address stays anywhere.
14. Access ends at once: sessions and tokens are gone. The WebSocket side of this also holds for a lock, a role change
    and a role that loses a permission or is deleted: the channel authorisation carries the account id in
    `channel_data`; open connections of the account are closed, and the WebSocket server asks again whether the account
    may have the channel when it is subscribed (`CheckedSubscriptions`), because the signature has no expiry and only
    subscribed connections can be closed. The server subscribes the private channels of the application only, and one
    socket belongs to one account: a channel nobody signed could name somebody else and hide the socket from the
    closing. Messages of clients are not passed on. No queue worker is involved.
15. Lock order: the invitation rows the removal changes, then the accounts in id order, then the role rows, then the
    operator lock of `RoleGuard` after the change. That is the order of a redemption. The login-method guard (rule 6) is
    **not** taken: a removal takes no way to sign in from an account that stays, and holding the guard while waiting for
    rows would break rule 6.

## Rejected alternatives

- Warning only, then applying (operator changes): the lockout is exactly what the operator did not intend.
- Counting locked accounts: blocks every removal of a provider for good, see 4.
- A second "usable" definition in the controllers: it would drift from the account's own rule.
- A lock per account in the operator check: queries and locks that grow with the accounts (about 18 000 queries for
  1500 accounts, measured).
- A force flag for the operator: the remedy exists and is cheap.
- Anonymising the row instead of deleting it: it would keep a key, a role and references that nobody may use.
- Keeping the username only in the accounts table as a tombstone: a second table for one label the log can carry.

## Consequences

An operator's change waits for the self-service changes and redemptions that hold the guard shared, and they wait for
it. A locked account that is unlocked later may have no way in; it needs a recovery invitation. Log entries of an
account that was removed keep the address of origin of its redemption until the retention removes them.

## Enforced by

`tests/Feature/Admin/OperatorLockoutGuardTest.php`, `tests/Feature/Admin/MethodRedemptionLockTest.php`,
`tests/Concurrency/OperatorLockoutRaceTest.php`, `tests/Feature/Auth/FirstPasskeyTest.php` (rules 1 to 9);
`tests/Feature/Admin/RemoveUserTest.php`, `RemoveUserMailTest.php`, `RemoveUserLiveTest.php`,
`tests/Concurrency/RemoveAccountRaceTest.php`, `tests/Concurrency/LiveRevocationTest.php` (rules 10 to 15).

## Revisit when

A command-line path appears that removes a method or an account, passkey or password get a switch (the check finds its
accounts through `identities` and would not see them), a table that names an account is added without a rule in 11, the
queue moves off the database, or the number of accounts makes the single lock a problem.

## References

- Issues [#222](https://github.com/strausmann/tesserarr/issues/222),
  [#284](https://github.com/strausmann/tesserarr/issues/284)
