<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0046: PHP gets only complete requests and does not wait for slow readers

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0044](0044-a-body-is-read-only-within-its-limit.md)

## Decision

1. The web server reads a request body completely before PHP starts on the request, and collects PHP's answer before it
   sends it. Files of `public/` and the WebSocket path are not touched.
2. The first stage takes a body of at most 1.25 MiB. The limits of the routes (ADR-0044) apply behind it.
3. A body that did not end within 10 seconds is answered with `408` by the web server. The app refuses a body shorter
   than its declared length (`400`) as a second check.

## Context

PHP has few threads (two per CPU core), and one served a request from its first to its last byte, so a connection that
sent or read slowly kept it busy.

## Rejected alternatives

- A second, internal forwarding step with a bounded buffer (`reverse_proxy` with `request_buffers`): the bound is per
  request, and a body above it is streamed on, so holding a whole body back needs the same memory. It also adds a hop
  that changes which client address and which proxy PHP sees, and passes on what it got when reading failed.
- More PHP threads or shorter timeouts: more slow connections fill them again, and honest slow uploads fail earlier.

## Consequences

Bodies and answers are held in memory. A held body costs about four times its size while it arrives; about 900 MB were
measured with 200 bodies of 1.2 MB at once. Nothing bounds the number of connections: a proxy in front has to, per
client. A chunked body that takes 9 seconds or more is refused, also when it is complete. `intercept` is marked
experimental in Caddy.

## Enforced by

`scripts/smoke/body-limits.sh`, `tests/Feature/RequestBodyLimitTest.php`.

## Revisit when

A route has to take a body above the first stage or stream its answer, the memory need is too high for a supported host,
or Caddy offers a bound over all buffered requests.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#352](https://github.com/strausmann/tesserarr/pull/352)
