<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0027: Production does not start with an empty or placeholder secret

- **Status:** superseded
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** [ADR-0033](0033-each-process-gets-only-the-secrets-it-needs.md)
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0010](0010-forward-auth-as-a-second-entry-path.md)

## Context

The shipped `env.example` marks secrets with `CHANGE_ME`. The values were accepted as they stood, and PostgreSQL keeps
the password of its first start (#12).

## Decision

1. In production the central instance does not start while a required secret is empty or `CHANGE_ME`: `APP_KEY`, the
   two personal data keys, the database password (unless a database URL is set) and, with Reverb on, its three values.
2. This holds for web requests, the queue worker, the scheduler, Reverb, `tesserarr:migrate` and `tesserarr:pii:rotate`.
   The message names the variables and never a value.
3. The compose template checks the database password before PostgreSQL is initialised with it.
4. Other commands run, so keys can still be generated. Satellites and non-production environments are not checked.

## Rejected alternatives

- A warning in the log or in the self-test: the instance would run with a publicly known secret until somebody reads it.
- Generating missing secrets at start: they would live only in a container and be lost with it.

## Consequences

An installation that ran with a placeholder value stops at the next upgrade until the value is replaced.

## Enforced by

`tests/Feature/Runtime/RequiredSecretsTest.php`.

## Revisit when

A required secret is added, or secrets come from a source other than the environment.

## References

- Issue [#12](https://github.com/strausmann/tesserarr/issues/12), pull request
  [#301](https://github.com/strausmann/tesserarr/pull/301)
