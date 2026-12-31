<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0038: Without `users.view`, no answer says whether an account id exists

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** 0032

## Context

Account ids are sequential. Permissions other than `users.view` let an actor name an account by its id (`users.manage`,
`invitations.create`), and the answers told an unknown id from a forbidden one.

## Decision

1. An actor without `users.view` gets the same answer for an unknown account and for one they may not act on: 403 on
   a route with the account in its path, the answer of an unknown account where the id is a field of the request.
2. Both are found out with the same queries, and the refused attempt is logged the same way, with the id.
3. Routes with `{user}` are covered in one place (`HideUnseenAccounts`), so a new route cannot forget it.
4. An actor with `users.view` is answered as before.

## Rejected alternatives

- `users.manage` implies `users.view`: it would change what existing roles may see.
- A check in each controller: a new route could leave it out.
- Random account ids: a migration of every reference for one permission combination.

## Consequences

The refused attempt of such an actor names the account in the context of the audit entry, not as its subject. A new
route that changes an account has to be named in the middleware.

## Enforced by

`tests/Feature/Security/UnseenAccountRoutesTest.php`, `InvitationAccountProbeTest.php`.

## Revisit when

`users.view` stops being a permission of its own.

## References

Issue #34.
