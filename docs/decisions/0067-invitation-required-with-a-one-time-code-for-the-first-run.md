<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0067: Invitation required; the first run takes a one-time code

- **Status:** accepted
- **Date:** 2026-11-26
- **Deciders:** maintainer
- **Applies to:** `app/Invitations/`, the invitation and setup pages
- **Supersedes:** [ADR-0004](0004-invitation-required-sign-in-delivers-identity.md)
- **Superseded by:** none
- **Related:** [ADR-0010](0010-forward-auth-as-a-second-entry-path.md),
  [ADR-0030](0030-containing-an-account.md),
  [ADR-0058](0058-auto-link-by-verified-address-is-limited.md),
  [ADR-0068](0068-sign-in-methods-second-factors-and-fresh-proofs.md)

## Decision

1. Access comes only from a redeemed invitation. There is no sign-up, whatever a sign-in method says about a person.
2. A sign-in method states who someone is, never whether they may enter.
3. An invitation is a random value of at least 128 bits, stored only as a hash, redeemable once and atomically, with an
   expiry and revocable until used. An invitation for a new account lasts seven days by default. It is handed on as a
   link or by mail; mail is optional.
4. Invitations are created in the interface, with `artisan` or through the API.
5. While no operator exists and the first run was never completed, the start page offers the setup. It takes a code
   that is written to the container log at start and by `tesserarr:setup-code`, is valid once and for 24 hours, and is
   limited in attempts. It is an invitation of its own kind, redeemed the same way. Once an operator exists this way is
   closed for good; the way back is an invitation by `artisan`.
6. An account can have several sign-in methods. Grants, quotas and history belong to the account, not to a method.
7. A recovery invitation binds a new sign-in method to an existing account and keeps its grants, quotas and history. It
   is the last resort when every factor is lost.
8. Linking by a confirmed address binds only to an existing account and never creates one.
9. A redemption is logged with the account, the identity, the method, the time and the client address. A link or code
   that is already unusable when it is opened leaves no entry; a refusal while a password or passkey redemption is
   reserved or completed is logged without an account.

## Context

Tesserarr hands out access to a private library, and its sign-in methods know very different things about a person.
A setup where whoever arrives first becomes the owner would let anybody who reaches a fresh instance take it over.

## Rejected alternatives

- Letting a sign-in method decide who gets in: admission would be as weak as the weakest of them.
- Open registration in which the first account becomes the operator.
- A first invitation by `artisan` only, as before.

## Consequences

Until it is redeemed, a link or code is the key: whoever gets it first can bind their own identity. Reading the setup
code needs access to the container log or the command line. A redemption through OIDC, Plex or the header sign-in that
is refused is rolled back as a whole and leaves no entry in the audit log. What a recovery invitation may do and what it
ends is proposed in ADR-0030 and ADR-0037.

## Enforced by

`tests/Feature/Invitations/SetupTest.php`, `tests/Feature/Invitations/RedeemPageTest.php`,
`tests/Unit/Invitations/InvitationServiceTest.php`, `tests/Concurrency/InvitationRedeemTest.php`,
`tests/Feature/Auth/OidcAutoLinkTest.php`.

## Revisit when

Tesserarr is meant for a much larger or open circle.

## References

- `website/src/content/docs/admin/invitations.md`
