<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0058: Linking a provider identity by verified address is off by default and limited

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** OpenID Connect sign-in (`app/Identity/Oidc/`)
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0067](0067-invitation-required-with-a-one-time-code-for-the-first-run.md),
  [ADR-0068](0068-sign-in-methods-second-factors-and-fresh-proofs.md),
  [ADR-0029](0029-an-own-second-factor-is-asked-for-at-every-sign-in.md)

## Decision

1. For each OpenID Connect provider the operator may let an unknown identity be linked to an account by its address.
   This is off by default.
2. It needs `email_verified` from the provider and the same confirmed address on the account.
3. It never links an account with an administrative permission, a locked account, or an account that already has
   another `sub` of that provider.
4. Nothing is linked to an account without a second factor of its own. A linked identity asks for that factor, and
   until it has been proven through it, the identity stops working when the factor is gone.
5. The holder is told by mail about every such link.
6. Without these conditions an identity is linked only by the person, from their own account, or by redeeming an
   invitation (ADR-0067).

## Context

Linking by address trusts the provider with the account. Control of an address at a provider alone must not be enough
to take an account over.

## Rejected alternatives

None recorded.

## Consequences

Where the option is on, a friend whose account has the confirmed address and a second factor of its own can sign in
with the provider without linking first. Operators always link by hand.

## Enforced by

`tests/Feature/Auth/OidcAutoLinkTest.php`, `tests/Concurrency/OidcFirstSignInTest.php`.

## Revisit when

Another method can deliver a verified address.

## References

- `website/src/content/docs/admin/login-methods.md`
