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

1. The web server reads a request body completely before PHP starts on the request, and collects PHP's answer, already
   compressed, before it sends it. Built files are sent from disk, compressed at build time.
2. The first stage takes a body of at most 1.25 MiB. The limits of the routes (ADR-0044) apply behind it.
3. A body shorter than its declared length is answered with `408`, and a body that holds data without a declared length
   with `411`, both by the web server. The app refuses a short body (`400`) as a second check. An empty chunked body,
   one that breaks off before its first byte and an HTTP/1.0 request without a length reach PHP as no body.
4. A body has 10 seconds to arrive, an answer 120 seconds at most to be taken (a client that takes nothing is ended
   after about a minute), a connection 2 minutes between requests.
5. The web server's heap is limited to 70 % of the container's memory; the compose file limits the web container to
   2 GiB.

## Context

PHP has few threads (two per CPU core), and one served a request from its first to its last byte, so a connection that
sent or read slowly kept it busy.

## Rejected alternatives

- A second, internal forwarding step with a bounded buffer (`reverse_proxy` with `request_buffers`): the bound is per
  request, and a body above it is streamed on, so holding a whole body back needs the same memory. It also adds a hop
  that changes which client address and which proxy PHP sees, and passes on what it got when reading failed.
- More PHP threads or shorter timeouts: more slow connections fill them again, and honest slow uploads fail earlier.
- Telling a broken chunked body by the time it took: Caddy drops the read error, and a client that closes early would
  pass. Browsers, the satellite and the usual scripts declare the length.
- A small limit on every path and a large one per route: a slow-body flood takes one of the large routes, and the web
  server cannot check their sign-in.

## Consequences

Bodies and answers are held in memory. 2 GiB held in every measurement: 400 unfinished bodies of 1.25 MiB and 2,000
clients that never read at once, also next to normal use. 1 GiB held either of the two only on an otherwise idle server.
With less than 2 GiB, or beyond these numbers, such an attack can restart the container. Nothing bounds the number of
connections, so a proxy in front has to limit them per client. A proxy that sends bodies on without their
length does not work in front. `intercept` is marked experimental in Caddy.

## Enforced by

`scripts/smoke/body-limits.sh`, `scripts/smoke/memory.py`, `tests/Feature/RequestBodyLimitTest.php`,
`tests/Unit/Runtime/ProductionComposeTest.php`.

## Revisit when

A route has to take a body above the first stage or stream its answer, a download takes longer than the answer has, the
memory need is too high for a supported host, or Caddy offers a bound over all buffered requests.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#352](https://github.com/strausmann/tesserarr/pull/352)
