<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0054: Mail goes over SMTP or JMAP, and PGP is optional for each recipient

- **Status:** accepted
- **Date:** 2026-11-24
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0040](0040-only-the-tesserarr-jmap-and-smtp-mailers.md),
  [ADR-0049](0049-agpl-with-a-cla-and-an-mit-jmap-package.md)

## Decision

1. The operator chooses SMTP or JMAP for the mail of the application.
2. A recipient may store a public PGP key; mail to them is then encrypted.
3. Without a key the mail is sent unencrypted, or, by a setting of the operator, not at all.
4. JMAP is spoken by an own client, the package `packages/laravel-jmap-client`.
5. PGP is done in PHP with `php-privacy/openpgp`.

## Context

Mail carries invitation and recovery links. When this was decided, the one maintained JMAP client on Packagist was
licensed AGPL-3.0-only and Tesserarr was MIT.

## Rejected alternatives

- That JMAP package: its licence did not fit an MIT project or an MIT package.
- PECL `gnupg`: it needs libraries in the image and a writable key folder.
- `singpolyma/openpgp-php`: no release since August 2024.

## Consequences

The JMAP client is maintained here.

## Enforced by

`tests/Feature/Mail/`, `tests/Unit/Mail/` and the check that reads the encrypted mail with GnuPG.

## Revisit when

A maintained PHP JMAP client with a permissive licence appears, or the PGP library stops being maintained.

## References

- `packages/laravel-jmap-client/`, `website/src/content/docs/admin/mail.md`
