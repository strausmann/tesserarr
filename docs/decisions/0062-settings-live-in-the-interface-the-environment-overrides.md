<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0062: Settings are kept in the interface; the environment overrides only in an emergency

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** `app/Settings/`, the settings page and commands
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0027](0027-no-start-with-placeholder-secrets.md),
  [ADR-0033](0033-each-process-gets-only-the-secrets-it-needs.md)

## Decision

1. The general settings of the operator are set in the interface and stored in the database.
2. What is needed before that, or must not be changed from the interface, stays in the environment: database access,
   keys, the role, `APP_URL` and the trusted proxies.
3. An environment variable for a general setting overrides it; the field is then locked and says so.
4. Every general setting can also be read and set on the command line.

## Context

Settings in environment variables need access to the host and a restart. A way back without the interface has to stay.

## Rejected alternatives

- Environment variables for everything: every change needs the host.

## Consequences

A value can have two sources; the page shows which one is in force.

## Enforced by

`tests/Feature/Settings/EnvOverrideTest.php`, `tests/Feature/Settings/GeneralSettingsTest.php`.

## Revisit when

A setting is needed by a process that cannot read the database.

## References

- `website/src/content/docs/admin/settings.md`
