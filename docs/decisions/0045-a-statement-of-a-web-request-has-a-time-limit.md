<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0045: A database statement of a web request has a time limit

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0044](0044-a-body-is-read-only-within-its-limit.md)

## Decision

1. Every connection of a web process sets PostgreSQL's `statement_timeout` to 20 seconds, below PHP's
   `max_execution_time` of 30 seconds.
2. A command line process has no limit: migrations, restore, queue workers, scheduler, satellite.
3. A request that runs into the limit answers 503 with `Retry-After` and says that it took too long; a submitted form
   goes back with that message.
4. Work that needs longer than the limit belongs in a queued job.

## Context

PHP's execution time does not count the time a process waits for PostgreSQL, so a slow statement kept running and
holding its connection after nobody waited for the answer, and ended as a plain 500.

## Rejected alternatives

- A limit on the database role or server: it would also stop migrations, restore and clean-up runs.
- A setting for the length: no case needs another value.

## Consequences

A statement that a web request cannot finish in 20 seconds fails for everyone, and has to be made cheaper or moved
into a job.

## Enforced by

`tests/Feature/Catalog/StatementLimitTest.php`.

## Revisit when

A web request has to run a statement that cannot be made cheaper and cannot be queued.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
