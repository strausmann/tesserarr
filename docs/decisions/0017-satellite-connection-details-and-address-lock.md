<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0017: Satellite connection details and the per-address lock

- **Status:** accepted
- **Date:** 2026-12-12
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0013](0013-satellite-pull-model.md), [ADR-0016](0016-single-authorization-function.md)

## Context

ADR-0013 fixed the pull model but left the connection details open. A satellite talks to the central instance over the
internet, often through a reverse proxy, and its token is the only credential on that path. Failed token checks must be
bounded without letting a stranger lock out every satellite, which happens easily when all satellites share the proxy's
address.

## Decision

1. A satellite holds its own token with exactly `satellite.execute`, sent only as `Authorization: Bearer`, never in a URL
   or query string. Certificate checking cannot be switched off (a CA file is the only way); the satellite never updates
   itself.
2. Every heartbeat carries the protocol version; an unsupported version is answered with `426` and the list of supported
   versions. After `401`, `403` or `426` the satellite waits 15 minutes; on network or `5xx` errors it backs off
   exponentially from 1 to 60 seconds with ±25 % jitter.
3. Failed token checks are counted per resolved client address (`TESSERARR_TRUSTED_PROXIES` must be set behind a proxy).
   After 10 failures in 5 minutes the address is locked for 5 minutes (`429`). Each failure during a lock restarts it; a
   repeated lock of the same address within an hour doubles its length, up to one hour.
4. A request with a **valid** satellite token passes a locked address. The lock bounds noise and log flooding, not
   guessing: a token is `tsr_` plus 40 random alphanumeric characters (about 238 bits).

## Rejected alternatives

- Limiting per token id: a guess contains the id, so failures cannot be attributed, and knowing an id would let anyone
  lock that satellite out.
- Locking valid requests too: one stranger behind a shared proxy address would keep every satellite offline.

## Consequences

Behind a reverse proxy without `TESSERARR_TRUSTED_PROXIES` all satellites share one address and one lock; the
documentation states this. Valid satellites keep working during an attack on their address.

## Enforced by

`tests/Feature/Satellites/ProtocolTest.php` (426 answer, valid token passes a locked address, lock extension and
escalation, other address unaffected).

## Revisit when

A first-pairing one-time key replaces the hand-over of the token (issue #67), or satellites need more than one ability.

## References

PR #225, plan task 18.
