<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0050: The repository is public before the first release

- **Status:** accepted
- **Date:** 2026-11-27
- **Deciders:** maintainer
- **Applies to:** the repository, its workflows and documentation
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0049](0049-agpl-with-a-cla-and-an-mit-jmap-package.md)

## Decision

1. The repository, its issues and pull requests and the documentation website are public.
2. Nothing that is published holds details of a real installation: no host names, domains, addresses, user names or
   tokens, not in code, documentation, examples, commit messages or images.
3. Vulnerabilities are reported as `SECURITY.md` says, not in a public issue.

## Context

The repository was to stay private until after version 0.1.0. The minutes of GitHub Actions of a private repository
cost money, which ended that plan.

## Rejected alternatives

- Private until after 0.1.0: the cost of the Actions minutes.

## Consequences

Every commit and comment is read by anybody at once. Checks that GitHub offers to public repositories, such as CodeQL
and the assistant for the licence agreement, are available.

## Enforced by

The checks `Privacy / secret scan` (`scripts/privacy_scan.py` and gitleaks) and `real-data scan` of the website.

## Revisit when

A part of the project has to be kept private.

## References

- `CONTRIBUTING.md`, `SECURITY.md`
