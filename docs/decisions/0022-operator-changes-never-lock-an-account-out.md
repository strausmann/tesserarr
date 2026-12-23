<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0022: Operator changes never lock an account out of its last way to sign in

- **Status:** accepted
- **Date:** 2026-12-23
- **Supersedes:** none
- **Superseded by:** none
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
2. "Usable" has one definition: `LoginMethodGuard::methods()` (a password, a passkey while passkeys are on, an identity
   at an enabled provider, Plex or header sign-in). The operator rule counts with the same function as the account's
   own removals (`LoginMethodGuard::assertNoneLockedOut`), never with a second rule.
3. An account is affected when it has an identity of the method, is not locked, has at least one usable way before the
   change and none after it. An account with no usable way before loses nothing and is not counted.
4. **Locked accounts do not count.** A locked account cannot sign in whatever happens, and unlocking is an operator act
   with the recovery invitation as the remedy. Counting them would block removing any provider for good: there is no
   user deletion, and a locked account cannot be sent an invitation.
5. The refusal answers 422, names the number of accounts (`affected`, never the accounts) and is written to the audit log
   as denied with that number. Web: an error on the field of the change. API style: `{"error":
   "login_method_in_use", "message", "affected"}`.
6. The check runs inside the change's transaction: the change first, then the barrier `login-methods.check`, then the
   advisory lock of each candidate account (`LoginMethodGuard::lockKey`, in ascending account id), then the count. This
   is the order of the account's own removals (change, then advisory lock), so two operators, or an operator and an
   account, serialise on the same locks and none waits in a circle. Of two changes that together would leave an account
   without a way, one is applied and the other refused.
7. Exempt, on purpose: the factor reset (`FactorReset`) issues a recovery invitation in the same transaction, so the
   account always keeps a way back. No command-line path removes a method or switches one off (`tesserarr:settings:set`
   handles the general settings of the registry only, not the `login.*` switches; locking an account is reversible), so no emergency exception exists.

## Rejected alternatives

- Warning only, then applying: the lockout is exactly what the operator did not intend.
- Counting locked accounts: blocks every removal for good, see 4.
- A second "usable" definition in the controllers: it would drift from the account's own rule.
- A force flag for the operator: the remedy (recovery invitation, or a method for the account) exists and is cheap.

## Consequences

The advisory locks are taken per candidate account, so the number of locks grows with the accounts holding an identity
of the method; fine at the size Tesserarr targets, to be reconsidered with thousands of accounts. A locked account that
is unlocked later may have no way in; it needs a recovery invitation.

## Enforced by

`tests/Feature/Admin/OperatorLockoutGuardTest.php` (each path, count, usable definition, locked and already-unusable
accounts, JSON shape, audit), `tests/Concurrency/OperatorLockoutRaceTest.php` (two operators, operator against the
account's passkey removal and identity unlink, deadlock counter).

## Revisit when

Accounts can be deleted, a command-line path appears that removes a method, or the number of accounts makes the per-account
locks a problem.

## References

- Issue [#222](https://github.com/strausmann/tesserarr/issues/222)
