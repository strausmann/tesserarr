<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0035: Every signed-in write checks the sign-in under its row

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0025](0025-removing-an-account-and-operator-changes.md),
  [ADR-0030](0030-containing-an-account.md)

## Context

A request passes its sign-in checks at its start. A lock or recovery that commits before the request writes left the
change in place, for settings, providers, keys and connections as much as for new access (#34).

## Decision

1. A route that writes for a signed-in actor (session, API token, satellite token) reads that actor's state under its
   own row, inside the transaction of the write (`App\Mfa\LiveSession`): the account not locked, the sign-in epoch
   unchanged, the token still there, the satellite not revoked. Otherwise nothing is written and the answer is 401
   or the sign-in page.
2. The actor's row is locked before the rows of the change; with invitation rows the order of ADR-0025 holds. Where
   several accounts are locked, `RoleGuard::lockAccounts` takes them in id order, all of them before any of their
   rows changes (a redeemed recovery link also takes the account this browser is signed in to), and does the check. Three locks
   keep one order with what else takes them: the row of an OIDC provider and the lock of the mail account come before
   the actor, the lock of the sign-in method guard comes after the account rows (a redemption takes it last).
3. The network is asked first and the transaction opened afterwards: no row is held over a call to another service.
4. Work a request leaves behind for an account checks it again: a job for a satellite is queued under the actor's
   row, and a run of "Test all" ends before its next step when its account is locked, recovered or gone.
5. A wait for a lock that runs out ends the request with a message and nothing stored (503, or the form again), in one
   place for every writing route. "Back" to a form means a page of this instance: a Referer of another origin is
   dropped before any redirect is built from it.
6. A new writing route either does this or is listed with a reason in `ACTOR_CHECK_EXEMPT` (`tests/Support/Routes.php`).
   Exempt are routes nobody is signed in at, those that write the own session only, probes and own display preferences.

## Rejected alternatives

- One transaction per request in a middleware: it would hold rows over network calls and roll back the refusals that
  have to stay in the audit log.
- Checking again only for actions that grant access: changed settings and keys give access too.

## Consequences

A write takes one more row lock. Two writes of one account wait for each other.

## Enforced by

`tests/Feature/Security/RouteInventoryTest.php` (every writing route of the route registration: the sign-in ends
while it runs, and every statement that writes must follow the lock of the actor in the same transaction),
`tests/Concurrency/WriteDuringRecoveryTest.php`.

## Revisit when

A writing path appears that no route starts, or a new kind of sign-in is added.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
