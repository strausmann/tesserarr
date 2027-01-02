<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0065: Code is written for worker mode before worker mode arrives

- **Status:** accepted
- **Date:** 2026-11-25
- **Deciders:** maintainer
- **Applies to:** `app/`, `tests/PHPStan/`
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md)

## Decision

1. Version 0.1.0 does not run under Laravel Octane; worker mode comes later.
2. Already now no code keeps request state between requests: the rules are in `CONTRIBUTING.md`, "Worker-safe code".
3. Static analysis and a test with two users in one worker fail the build on a breach.

## Context

A worker serves many users from one memory, so leftover state shows one friend the data of another. Checking this
after the code exists means reviewing all of it.

## Rejected alternatives

- Adding the rules together with Octane: all code written until then would need a review.

## Consequences

Some habits of Laravel are not available. Moving to worker mode needs no cleanup of the application code.

## Enforced by

`tests/PHPStan/worker-safety.neon` and `tests/Worker/`.

## Revisit when

Octane is taken into use, or is given up as a plan.

## References

- Issues [#103](https://github.com/strausmann/tesserarr/issues/103),
  [#107](https://github.com/strausmann/tesserarr/issues/107)
