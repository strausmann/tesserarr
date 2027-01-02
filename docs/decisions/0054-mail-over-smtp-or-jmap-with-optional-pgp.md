<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0054: Mail goes over SMTP or JMAP, and PGP is optional for each recipient

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** `app/Mail/`, `packages/laravel-jmap-client/`
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0040](0040-only-the-tesserarr-jmap-and-smtp-mailers.md),
  [ADR-0049](0049-agpl-with-a-cla-and-an-mit-jmap-package.md)

## Decision

1. The operator chooses SMTP or JMAP for the mail of the application.
2. A recipient may store a public PGP key; mail to them is then encrypted.
3. Without a key the mail is sent unencrypted, or, by a setting of the operator, not at all.
4. JMAP is spoken by an own client, the package `packages/laravel-jmap-client`.

## Context

Mail carries invitation and recovery links. When this was planned, the project was still MIT and the one maintained PHP
JMAP client was AGPL-3.0-only. Since ADR-0049 that reason holds only for the MIT package, not for the application.

## Rejected alternatives

- That JMAP package: an MIT package cannot build on it.

## Consequences

The JMAP client is maintained here. PGP is done in PHP, with `php-privacy/openpgp`. Whatever the setting says, the code
sends nothing unencrypted when a stored key cannot encrypt, or to an account that a restore holds back (the hold is
proposed in ADR-0034).

## Enforced by

`tests/Feature/Mail/` and `tests/Unit/Mail/`. A separate CI job reads the encrypted mail with GnuPG; it is not a
required check.

## Revisit when

A maintained PHP JMAP client with a permissive licence appears, or the PGP library stops being maintained.

## References

- `packages/laravel-jmap-client/`, `website/src/content/docs/admin/mail.md`
