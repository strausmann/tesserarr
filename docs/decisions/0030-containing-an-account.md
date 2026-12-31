<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0030: What ends when an account is contained, and what needs a fresh confirmation

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0004](0004-invitation-required-sign-in-delivers-identity.md),
  [ADR-0025](0025-removing-an-account-and-operator-changes.md)

## Context

A lock, a recovery and a new password are how an operator or a person takes an account back. Sessions, links already
handed out and confirmations already possible must end with them (#34).

## Decision

1. A recovery link, a reset of second factors, a role change, entering the account address of an account on its page, making,
   editing or deleting a role with administrative permissions
   and switching "second factor for everybody" off need a fresh confirmation. Locking and revoking need none.
2. A recovery link is made in the interface or on the command line only: never through an API token, never for the own
   account. The owner of a confirmed address is told by mail, without the link.
3. Containing an account goes one way (`AccountContainment`). A lock, a redeemed recovery, a new password and a factor
   reset raise the sign-in epoch, drop "remember me", an address change waiting for its link, a sign-in method being
   linked, a sign-in still waiting for its second factor, an authenticator app not confirmed yet, and close the live
   connections after the commit (the session that changes the password stays). A recovery also revokes the API tokens of
   the account; a password change keeps them. Going back to a backup drops unconfirmed authenticator apps too. Every
   set-up of an authenticator app makes a new secret, which only the session that began it can read or confirm.
4. A lock and a redeemed recovery revoke every open link the account issued and every one made for it. A newer recovery link, a factor reset,
   a redemption and a replaced account address revoke the other open recovery links of the account.
5. A role change revokes, for good, the open invitations the account could no longer issue. Revoking an API token may
   take the invitations made with it along: the own ones always, another account's only with `invitations.revoke`.
   A session is written with the sign-in epoch the account was authenticated or raised with, never a later read.
   Issuing or revoking an invitation or API token, making, reactivating or removing a grant, changing a role and
   registering a satellite happen under the account row and are refused when the session ended meanwhile. A grant
   locks both accounts in id order.
6. An unconfirmed address is reserved for 24 hours from the first request, however often the account switches; then
   the account waits 24 hours for that address, also after an operator released it.
7. `mail.without_key=withhold` holds for every mail; an address that could not be mailed is not requested.
8. Lock order stays that of ADR-0025: invitation rows before accounts.

## Rejected alternatives

- A confirmation before lock and revoke: the emergency actions must stay quick.
- A recovery link through the API: a token cannot present a second factor.
- Keeping links of a demoted account until redemption refuses them: a later promotion would revive them.

## Consequences

An account without a second factor cannot confirm these actions and sets one up first. The one exception: an account with
neither a factor nor a confirmed address adds its first PGP key with its password. The token API never made recovery
links (it ignores the field `user`), so no script changes. What a session proves or may do changes only under a new
session id.

## Enforced by

`tests/Feature/Security/ContainmentTest.php`, `tests/Concurrency/ContainmentRaceTest.php`,
`tests/Feature/Mail/OutgoingMailTest.php`.

## Revisit when

A token can carry a fresh factor, or a new way into an account or a new kind of link is added.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
