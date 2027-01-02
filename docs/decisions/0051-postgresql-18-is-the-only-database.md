<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0051: PostgreSQL 18 is the only supported database

- **Status:** accepted
- **Date:** 2026-11-25
- **Deciders:** maintainer
- **Applies to:** the database of the application, tests, CI and Compose
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md),
  [ADR-0052](0052-migrations-run-in-their-own-step-after-a-backup.md)

## Decision

1. The central instance runs on PostgreSQL 18, and on nothing else: no other database and no other major version.
2. Tests run against PostgreSQL 18 as well, never against SQLite. The satellite has no database.
3. The image carries the client tools of the same major version.
4. A new major version is taken only after its first minor releases, with a release that names the new image.

## Context

18.7 was a mature release, supported until November 2030, while 19 was brand new. The code relies on
PostgreSQL itself, for example on advisory locks, so tests on another database would prove little.

## Rejected alternatives

- PostgreSQL 19 at once: it is taken after 19.1 or 19.2.
- SQLite for tests: it has no advisory locks.

## Consequences

An operator cannot bring an older or newer server. A new major version means moving the data with a dump; the backup
tools of the image cannot read a server newer than themselves.

## Enforced by

The pinned image in `deploy/compose.yaml`, `compose.dev.yaml` and `.github/workflows/ci.yml`. A connection to another
version is not refused at run time.

## Revisit when

PostgreSQL 19.1 or 19.2 is out, or the end of support of 18 comes near.

## References

- Issue [#102](https://github.com/strausmann/tesserarr/issues/102)
- `website/src/content/docs/admin/backups-and-upgrades.md`, "Upgrade PostgreSQL to a new major version"
