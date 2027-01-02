<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0066: Semgrep is the security analysis of the PHP code

- **Status:** proposed
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** the analysis workflows
- **Supersedes:** none
- **Superseded by:** none

## Decision

1. Semgrep Community Edition scans PHP and JavaScript/TypeScript, and a finding fails the job.
2. CodeQL scans what it supports beside it: JavaScript/TypeScript and the workflows.

## Context

CodeQL does not analyse PHP, and the application is written in it.

## Rejected alternatives

- CodeQL alone: it leaves the PHP code unscanned.

## Consequences

Two tools report security findings.

## Enforced by

`.github/workflows/semgrep.yml` and `.github/workflows/codeql.yml` run the analyses; neither is a required check.

## Revisit when

CodeQL supports PHP.

## References

- `CONTRIBUTING.md`, "Local CI checks"
