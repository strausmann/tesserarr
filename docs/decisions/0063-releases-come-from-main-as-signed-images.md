<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0063: Releases come from main as signed images; milestones give previews

- **Status:** accepted
- **Date:** 2026-11-26
- **Deciders:** maintainer
- **Applies to:** `.releaserc.json`, the image workflows
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md),
  [ADR-0064](0064-renovate-keeps-dependencies-current.md)

## Decision

1. semantic-release derives versions from Conventional Commits on `main`. The preview workflow numbers the previews of
   a milestone `rc.N`.
2. An image is published to GHCR and Docker Hub, signed, with an SBOM and provenance.
3. A merge into a milestone branch publishes a preview image, as long as that version is not released. A merge that
   changes only Markdown, documentation, the website, the issue and pull request templates or the label list publishes
   none.

## Context

The maintainer's project Labelyard delivers this way, and Tesserarr follows it: releases come from `main`, and the
features of a minor version are collected on a milestone branch (`CONTRIBUTING.md`).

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
