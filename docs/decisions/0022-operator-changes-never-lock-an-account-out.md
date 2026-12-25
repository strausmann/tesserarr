<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0022: Operator changes never lock an account out of its last way to sign in

- **Status:** superseded
- **Date:** 2026-12-23
- **Supersedes:** none
- **Superseded by:** [ADR-0025](0025-removing-an-account-and-operator-changes.md)
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0015](0015-login-methods-and-upstream-mfa-trust.md)

## Context

An account may not remove its own last working way to sign in (`LoginMethodGuard::assertKeepsOne`). An operator could
still take that way away: deleting an OIDC provider deletes its identities, and switching a provider, Plex or the header
sign-in off makes the identities there useless. The accounts concerned were locked out without a warning (#222).

## Decision

1. Four operator changes are refused while any account would lose its last usable way to sign in: deleting an OIDC
   provider, switching an OIDC provider off, switching Plex off, switching the header sign-in off. Enabling is never
   refused. Other edits of a provider (name, order, scopes) are not.
2. "Usable" has one definition: `LoginMethodGuard::methods()`: a set password, a passkey while passkeys are on, and an
   identity at an enabled provider, Plex or header sign-in. The rows of the method `password` and `passkey` (provider
   `local`, made when an invitation is redeemed) are no way in; the password and the passkeys are counted once. The
   operator rule counts the same, set-based, and a test holds the two against each other.
3. An account is affected when it holds a usable identity of the method, is not locked, and has no usable way after the
   change. An account with no usable way before loses nothing and is not counted.
4. **Locked accounts do not count.** A locked account cannot sign in whatever happens, and unlocking is an operator act
   with the recovery invitation as the remedy. Counting them would block removing any provider for good: there is no
   user deletion, and a locked account cannot be sent an invitation.
5. The refusal answers 422, names the number of accounts (`affected`, never the accounts) and is written to the audit log
   as denied with that number. Web: an error on the field of the change. API style: `{"error":
   "login_method_in_use", "message", "affected"}`.
6. One lock serialises everything: the transaction lock `LoginMethodGuard::GLOBAL_LOCK`. The operator takes it exclusively
   after the change and reads and counts the accounts only then. A self-service removal (after its change, before the
   lock of its account), the creation of a Plex or header identity (a redemption) and a link take it shared; the latter
   two check again, under it, that the method is on and refuse when it is not. So an account made or linked while the
   method is on is either counted by the operator or finds the method off. OIDC needs none of this: its identities are
   serialised by the row of the provider, which the operator holds before the check. Order everywhere: change, lock
   of the guard, count. A link locks the row of the account before it takes the guard: an operator who writes a setting holds a
   key-share lock on his own row (the foreign key `updated_by`) and waits for the guard exclusively, so nothing may hold the
   guard shared while it waits for a row.
7. A removal that does not lower the count of usable ways is allowed, so an account with no usable way can still drop a
   dead entry (an identity of a provider that is switched off). Removing the last usable way stays refused.
8. Exempt, on purpose: the factor reset (`FactorReset`). It deletes passkeys, which are a way to sign in, but issues the
   account a recovery invitation in the same transaction; the account has a way back for as long as that invitation is
   valid. No command-line path removes a method or switches one off (`tesserarr:settings:set` handles the general
   settings of the registry only, not the `login.*` switches; locking an account is reversible), so no emergency
   exception exists.
9. Not covered, because the settings do not show it: a wrong client secret, scopes or issuer of a provider (issuer and
   client ID are locked while identities exist), the environment variables of the header sign-in (secret, proxies,
   subject header), `TESSERARR_PASSKEY_RP_ID` and a changed `APP_URL`. Passkey and password have no switch in the
   interface or on the command line in this version.

## Rejected alternatives

- Warning only, then applying: the lockout is exactly what the operator did not intend.
- Counting locked accounts: blocks every removal for good, see 4.
- A second "usable" definition in the controllers: it would drift from the account's own rule.
- A lock per account in the operator check: a number of queries and of locks that grows with the accounts (about 18 000
  queries for 1500 accounts, measured; `max_locks_per_transaction` is a limit of its own). The single lock needs a constant 11.
- A force flag for the operator: the remedy (recovery invitation, or a method for the account) exists and is cheap.

## Consequences

An operator's change waits for the self-service changes and redemptions that hold the lock shared, and they wait for it:
short, since each holds it only from its change to its commit. A locked account that is unlocked later may have no way
in; it needs a recovery invitation.

## Enforced by

`tests/Feature/Admin/OperatorLockoutGuardTest.php` (each path, the count, the usable definition, locked and
already-unusable accounts, dead entries, JSON shape, audit), `tests/Feature/Admin/MethodRedemptionLockTest.php` (each
side takes the lock in its mode), `tests/Concurrency/OperatorLockoutRaceTest.php` (two operators, an operator against the
account's passkey removal, unlink and link, a Plex redemption, with the deadlock counter),
`tests/Feature/Auth/FirstPasskeyTest.php` (accounts made by a real redemption).

## Revisit when

Accounts can be deleted, a command-line path appears that removes a method, passkey or password get a switch (the check
finds its accounts through `identities` and would not see them), or the number of accounts makes the single lock a problem.

## References

- Issue [#222](https://github.com/strausmann/tesserarr/issues/222)
