<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0033: Each process gets only the secrets it needs, and production does not start without them

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** [ADR-0027](0027-no-start-with-placeholder-secrets.md)
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0010](0010-forward-auth-as-a-second-entry-path.md), [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md)

## Context

The shipped `env.example` marks secrets with `CHANGE_ME`, and the values were accepted as they stood (#12). The
compose template also gave every container the whole `.env`, so the process that browsers open sockets to held the
keys of the personal data although it reads none of them.

## Decision

1. In production the central instance does not start while a required secret is empty or `CHANGE_ME`: `APP_KEY`, the
   two personal data keys, the database password (unless a database URL is set) and, with Reverb on, its three values.
2. This holds for web requests, the queue worker, the scheduler, `tesserarr:migrate` and `tesserarr:pii:rotate`. The
   Reverb server is checked for the database password and its own three values only. The message names the variables and
   never a value.
3. The Reverb service of `deploy/compose.yaml` does not read `.env` as a whole: it is given the database settings,
   `APP_URL` and the `REVERB_*` values, never `APP_KEY` or a key of the personal data.
4. The compose template checks the database password before PostgreSQL is initialised with it.
5. Other commands run, so keys can still be generated. Satellites and non-production environments are not checked.

## Rejected alternatives

- A warning in the log or in the self-test: the instance would run with a publicly known secret until somebody reads it.
- Generating missing secrets at start: they would live only in a container and be lost with it.
- A second `.env` file for Reverb: one more file for every installation to keep in step.

## Consequences

An installation that ran with a placeholder value stops at the next upgrade until the value is replaced. A variable
added for Reverb has to be listed in the compose file. Code that runs in the Reverb server must not decrypt anything.

## Enforced by

`tests/Feature/Runtime/RequiredSecretsTest.php`, `tests/Unit/Runtime/ProductionComposeTest.php`.

## Revisit when

A required secret is added, secrets come from a source other than the environment, or the channel check needs a key.

## References

- Issues [#12](https://github.com/strausmann/tesserarr/issues/12), [#34](https://github.com/strausmann/tesserarr/issues/34),
  pull request [#301](https://github.com/strausmann/tesserarr/pull/301)
