<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0068: Sign-in methods, second factors and fresh proofs

- **Status:** accepted
- **Date:** 2026-12-09
- **Deciders:** maintainer
- **Applies to:** `app/Identity/`, `app/Mfa/`, API tokens
- **Supersedes:** [ADR-0015](0015-login-methods-and-upstream-mfa-trust.md)
- **Superseded by:** none
- **Related:** [ADR-0029](0029-an-own-second-factor-is-asked-for-at-every-sign-in.md),
  [ADR-0030](0030-containing-an-account.md),
  [ADR-0037](0037-a-recovery-switches-off-the-other-ways-to-sign-in.md),
  [ADR-0067](0067-invitation-required-with-a-one-time-code-for-the-first-run.md)

## Decision

1. The operator switches each method on: passkey, username and password, OpenID Connect, Plex, and the header sign-in
   of a forward-auth proxy. There can be several OpenID Connect providers; an identity is the pair of provider and
   `sub`. An account may use several methods.
   An e-mail address is optional, where the operator allows it. A method delivers only the identity (ADR-0067).
2. The operator can require a second factor from everyone. Administrative permissions always need one. A passkey with
   user verification counts on its own; otherwise the factor is a passkey or an authenticator app.
3. An account has one set of ten recovery codes, made with its first second factor, shown once, stored as hashes, each
   valid once, renewable. It goes with the last factor. A factor reset by an operator signs the account out everywhere.
4. A security change needs a fresh passkey or authenticator proof, valid for one action. A password is not enough.
5. An account without any second factor sets up its first one after confirming its password. An account without a
   password takes one fresh OpenID Connect, Plex or header sign-in of the session, used once. Never through a linked
   identity that still waits for the account's own factor.
6. Changing a password needs the proof of point 4 and, where there is one, the current password. An account without a
   second factor therefore sets one up first.
7. Issuing an API token needs the proof. Seeing and revoking the own tokens does not; a token is shown only once.
8. What a method's own second factor counts is set per method: ask for Tesserarr's factor (the default), trust the
   sign-in, or, for OpenID Connect, trust it when proven.
9. "Proven" reads only `amr` of the ID token of this sign-in. `mfa` is enough. So is a knowledge factor (`pwd`, `kba`,
   `pin`) with a possession factor (`otp`, `hwk`, `swk`, `sms`, `tel`, `fido`, `rsa`, `totp`, `hotp`). Without `amr`,
   or with an `auth_time` that is missing or older than `max_age` plus 60 seconds, nothing is proven.

## Context

Friends sign in through different methods, several with a second factor of their own. Asking for another one annoys;
trusting blindly weakens the rule, most of all for operator rights.

## Rejected alternatives

- Trusting every upstream sign-in.

## Consequences

Proposed in ADR-0029: trust never counts for an account with administrative permissions, and an own factor is asked
for at every sign-in. ADR-0030 and ADR-0037 propose further cases for points 4 and 5. Linked methods are confirmed with
a fresh proof.

## Enforced by

`tests/Feature/Mfa/`, `tests/Feature/Auth/ConfirmationProofTest.php`, `tests/Feature/Settings/SecurityTest.php`.

## Revisit when

A sign-in method is added, or a provider's claim can prove more than `amr`.

## References

- `website/src/content/docs/admin/login-methods.md`, `website/src/content/docs/admin/mfa-and-recovery.md`
