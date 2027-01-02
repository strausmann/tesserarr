<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0070: Satellites dial out, and are registered in the interface or on the command line

- **Status:** proposed
- **Date:** 2027-01-02
- **Deciders:** maintainer
- **Applies to:** `app/Satellites/`, the satellite API and the Satellites page
- **Supersedes:** none
- **Supersedes on acceptance:** [ADR-0013](0013-satellite-pull-model.md)
- **Superseded by:** none
- **Related:** [ADR-0003](0003-hardlink-first-copy-only-with-space.md),
  [ADR-0008](0008-revocation-acts-on-both-paths.md), [ADR-0009](0009-two-separate-log-streams.md),
  [ADR-0012](0012-laravel-app-one-image-central-and-satellite-roles.md),
  [ADR-0014](0014-reachability-through-tunnels-no-own-relay.md)

## Decision

1. A satellite knows no users and no grants. It gets narrow jobs that the central instance has decided already.
2. It dials out. It fetches its jobs from the central instance over the token API and reports results; nothing on its
   host listens for the centre.
3. It has no access to the database or the queue of the central instance, only its own revocable token with exactly one
   permission, `satellite.execute`.
4. It checks the paths itself before it reads: a job that reads a folder names one of the roots configured on that
   satellite, and the path below it must resolve inside that root.
5. The exchange is robust by design: a heartbeat with version, protocol and capabilities; backoff with jitter; the job
   ID as idempotency key; an unsupported protocol answered with `426`; a job type the satellite lacks fails as
   `unsupported` at once.
6. A satellite never talks to the WebSocket server; the central instance broadcasts what a satellite reported.
7. A satellite is registered in the interface, with a fresh confirmation, or with `artisan`. Its token is shown once.

## Context

The file work has to happen where the files are, often on another machine than the central instance. A component there
that knows users or grants, or listens for the centre, would put the user management at risk on every such machine.

## Rejected alternatives

- A central instance that connects to the satellites: it would need an open port on every machine that holds media.

## Consequences

A compromised satellite costs that machine, not the user management. Jobs wait until the satellite fetches them. A
first pairing with a one-time key is a precondition of 0.2.0.

## Enforced by

`tests/Feature/Satellites/`, `tests/Unit/Satellites/`, `tests/Concurrency/SatelliteClaimTest.php`.

## Revisit when

A job has to start sooner than the next poll.

## References

- `website/src/content/docs/install/satellite.md`
