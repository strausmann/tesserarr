<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0064: Renovate keeps dependencies current, and the image is rebuilt weekly

- **Status:** accepted
- **Date:** 2026-11-25
- **Deciders:** maintainer
- **Applies to:** `renovate.json`, the Renovate and rebuild workflows
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0063](0063-releases-come-from-main-as-signed-images.md)

## Decision

1. Renovate, run by the project itself, proposes all version updates, digest pins included. Dependabot alerts stay on;
   Dependabot proposes no version updates.
2. An update merges by itself only when every check is green and `renovate.json` marks its kind for it.
3. The highest release is rebuilt every week with fresh base packages. The rebuild is released as a patch when it has
   no more critical and no more high findings than the published image and fewer of both together.

## Context

Renovate is what the maintainer uses in their projects. A published image ages even when no code changes.

## Rejected alternatives

- Dependabot version updates: replaced by Renovate.

## Consequences

Some updates reach a release without a person reading them; the checks and the limits in `renovate.json` stand between.

## Enforced by

Rule 3 by `.github/workflows/image-rebuild.yml` with `scripts/trivy_report.py`. Rules 1 and 2 are configuration
(`.github/workflows/renovate.yml`, `renovate.json`).

## Revisit when

An automatic merge breaks a release.

## References

- `CONTRIBUTING.md`, "Dependency updates (Renovate)"
- Issue [#106](https://github.com/strausmann/tesserarr/issues/106)
