<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0052: Migrations run in their own step, after a backup, and only go forward

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** `tesserarr:migrate`, the `migrate` service, `database/migrations/`
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0026](0026-restore-into-a-new-database.md),
  [ADR-0028](0028-migrate-waits-and-starts-over-before-the-first-migration.md)

## Decision

1. A one-off `migrate` service runs `tesserarr:migrate` before the other services start.
2. With migrations pending on a database that holds data, it writes a `pg_dump` backup first and migrates nothing when
   the backup fails. It keeps the newest backups, five by default.
3. Migrations only go forward. The way back is to restore the backup and start the previous image.
4. A release first adds what the new code needs and leaves what the previous release uses. Dropping or renaming a
   column or table, or tightening a constraint, comes in the next minor release at the earliest.

## Context

Installations are upgraded by their operators, who change the image tag. An upgrade has to leave them a way back.

## Rejected alternatives

None recorded.

## Consequences

An upgrade with migrations takes room for a dump. A column or table that became unused stays until a later minor release.

## Enforced by

`tests/Feature/Console/MigrateCommandTest.php`. The check `Upgrade — migrations from the last release` runs only once a
release with the application exists, and does not check the backup. The order "add first, remove later" is a rule of
review.

## Revisit when

A database grows so large that a dump before every upgrade is not practical.

## References

- `CONTRIBUTING.md`, `website/src/content/docs/admin/backups-and-upgrades.md`
