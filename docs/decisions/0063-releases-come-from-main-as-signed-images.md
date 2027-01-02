<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0063: Releases come from main as signed images; milestones give previews

- **Status:** accepted
- **Date:** 2026-11-26
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md),
  [ADR-0064](0064-renovate-keeps-dependencies-current.md)

## Decision

1. semantic-release derives versions from Conventional Commits and releases from `main` only.
2. Minor and major versions are collected on a `milestone/` branch and enter `main` with one merge commit; fixes go to
   `main` at any time.
3. An image is published to GHCR and Docker Hub and signed with cosign.
4. A merge into a milestone branch that changes what is in the image publishes a preview image, as long as that
   version is not released. Changes to documentation and the website alone publish none.

## Context

The maintainer's project Labelyard delivers this way, and Tesserarr follows it. A milestone is tried out before it is
released.

## Rejected alternatives

None recorded.

## Consequences

Commit subjects decide version numbers. A milestone is released as a whole or not at all.

## Enforced by

The release guard (`scripts/release_impact.py`), the check `release-impact` and `.github/workflows/docker-publish.yml`.

## Revisit when

A second release line has to be supported.

## References

- `CONTRIBUTING.md`, "Milestones, branches and releases"
