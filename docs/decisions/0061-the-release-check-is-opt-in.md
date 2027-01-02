<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0061: Asking GitHub for a newer release is off until the operator turns it on

- **Status:** accepted
- **Date:** 2026-11-26
- **Deciders:** maintainer
- **Applies to:** `app/Updates/`, `TESSERARR_RELEASE_CHECK`
- **Supersedes:** none
- **Superseded by:** none

## Decision

1. With the default, Tesserarr sends nothing to anybody to learn of new releases.
2. With `TESSERARR_RELEASE_CHECK=true` it asks the releases of the project on GitHub, without a token or anything about
   the installation.
3. From the answer only a plain version number is used.

## Context

The check was first built as on by default. It is an outgoing request of a self-hosted application that nobody had
asked for.

## Rejected alternatives

- On by default: an installation does not call out unasked.

## Consequences

Who leaves it off learns of releases elsewhere, also of security fixes.

## Enforced by

`tests/Feature/ReleaseCheckTest.php`.

## Revisit when

Security fixes need to reach operators through the application.

## References

- `website/src/content/docs/install/configuration.md`
