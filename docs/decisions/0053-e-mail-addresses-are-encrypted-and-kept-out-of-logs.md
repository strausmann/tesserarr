<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0053: E-mail addresses are stored encrypted and kept out of the logs

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** account addresses, PGP keys and logs (`app/Privacy/`)
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0068](0068-sign-in-methods-second-factors-and-fresh-proofs.md),
  [ADR-0042](0042-one-stored-form-for-each-username.md)

## Decision

1. Account addresses, addresses from OpenID Connect and public PGP keys are stored encrypted with a key of their own,
   not with `APP_KEY`; the key can be rotated.
2. An address is found through a blind index, an HMAC with another key of its own. An account address is unique.
3. The audit log and the application log never hold an address; the log channels replace what looks like one.
4. Queued work that holds personal data is queued encrypted.
5. A username is not an e-mail address. A password sign-in takes the username or the confirmed address, with the same
   answer for every failure.

## Context

Database dumps, backups and shared logs are more likely to leave the machine than the running application.

## Rejected alternatives

- `APP_KEY` for the addresses: the personal data has a key of its own.

## Consequences

Addresses cannot be searched by part. Losing the key loses the addresses. None of this protects against somebody who
has taken over the running application.

## Enforced by

`tests/Feature/Privacy/`, `tests/Unit/Privacy/` and the check `PHP — plain-text sweep for personal data`, which is
required on milestone branches and not on `main`.

## Revisit when

A new field or a new log holds personal data.

## References

- `website/src/content/docs/admin/privacy.md`
