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
   several accounts are locked, `RoleGuard::lockAccounts` does the check. Two exceptions keep one order with what a
   sign-in takes: the row of an OIDC provider comes before the actor, and the lock of the sign-in method guard comes
   after the account rows (a redemption takes it last).
3. The network is asked first and the transaction opened afterwards: no row is held over a call to another service.
4. A new writing route either does this or is listed with a reason in `ACTOR_CHECK_EXEMPT` (`tests/Support/Routes.php`).
   Exempt are routes nobody is signed in at, those that write the own session only, probes and own display preferences.

## Rejected alternatives

- One transaction per request in a middleware: it would hold rows over network calls and roll back the refusals that
  have to stay in the audit log.
- Checking again only for actions that grant access: changed settings and keys give access too.

## Consequences

A write takes one more row lock. Two writes of one account wait for each other.

## Enforced by

`tests/Feature/Security/RouteInventoryTest.php` (every writing route of the route registration),
`tests/Concurrency/WriteDuringRecoveryTest.php`.

## Revisit when

A writing path appears that no route starts, or a new kind of sign-in is added.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
