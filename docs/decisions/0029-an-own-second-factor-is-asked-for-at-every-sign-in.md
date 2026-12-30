<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0029: An account's own second factor is asked for at every sign-in

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0015](0015-login-methods-and-upstream-mfa-trust.md)

## Context

[ADR-0015](0015-login-methods-and-upstream-mfa-trust.md) says who must have a second factor and when an upstream factor
counts. It does not say what happens to a factor somebody set up by choice. The code asked for it only where one was
mandatory, so sign-ins other than the passkey and the password with an authenticator app did not.

## Decision

1. An account with a confirmed authenticator app or a passkey proves a second factor in every session, whether or not a
   factor is mandatory for it.
2. The exceptions of ADR-0015 stay: a passkey sign-in with user verification counts on its own; an upstream sign-in
   counts only when its method is set to trust it (or to trust it when proven, and it is proven), never for an account
   with an administrative permission. Redeeming a recovery invitation with a new passkey is a passkey proof too: it
   opens the account although an earlier factor is still on it. Any other way of redeeming a recovery invitation for
   an account with a factor (a password, or an upstream sign-in the door would not let through) is
   no proof: without the person's tick that they were told, the invitation is not used up. This is checked where the
   invitation is consumed.
3. A session without that proof reaches only the routes that lead to it, and the pages whose proof is the token of
   their own link (address confirmation, invitation). This includes a session restored by "remember
   me", a session that was already open, and the channel authorisation of the live server. API tokens are not sessions
   and are not affected.
4. One place decides this (`MfaPolicy::requiredInSession`); no sign-in path has a check of its own.
5. Whether an account must **have** a factor is unchanged: a factor set up by choice can be removed again.

## Rejected alternatives

- A check in each sign-in path: a new path would be able to forget it.
- Making the factor mandatory once set up: the person could no longer remove it.

## Consequences

- A person who sets up a factor can rely on it for every way into the account.
- Sessions of such accounts that have proven nothing are asked once after an update.
- An account that only has a passkey and signs in with a password is asked for the passkey.

## Enforced by

`tests/Feature/Mfa/OwnFactorEveryDoorTest.php` and the route inventory in `tests/Feature/Mfa/EnforcementTest.php`.

## Revisit when

A sign-in method can prove that the person used a factor registered with Tesserarr.
