<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0024: Every limited route names its counter; shared counters are named on purpose

- **Status:** accepted
- **Date:** 2026-12-23
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** none

## Context

`throttle:N,M` alone keys a signed-in person by the account only (a guest by the address), so every route limited that
way shared one counter: polling the Plex sign-in (60 a minute) could make a satellite registration (20 a minute) answer
429, though nothing was registered. The same sharing also meant that a sensitive limit was only as good as the other
routes left it (#288, found in #287).

## Decision

1. Every route limited with `throttle:N,M` names its counter as the third parameter: `throttle:N,M,<counter>`. The
   counter is the name of the route as written in its file. A named limiter (`throttle:login`) has a counter of its own
   by its name.
2. No limit becomes looser for a single route: the numbers stay as they were.
3. Routes share a counter only on purpose, in `App\Http\Throttle\RouteCounters::SHARED`, with the reason: issuing a
   token (the token page and a satellite registration), guesses at the password, redeeming an invitation, the fresh proof
   for a sensitive action, the passkey step of the sign-in, connecting the mail account, tests of a connection. Spreading
   requests over such routes does not stretch the budget.
4. A key holds no address and no name in plain text: the framework hashes the identity (SHA-1 of the id, or of the
   domain and address for a guest), the counter name is a fixed route name.
5. The e2e sign-in empties every counter of the account (`RouteCounters::clearFor`), so specs that share an account do
   not use up each other's limits. Production keeps its limits.
6. The page tells a 429 from a fault wherever it sends a request (`lib/throttled.ts`: the session API, Inertia visits
   and forms), in English and German.

## Consequences

A new limited route needs a counter name; a shared one needs an entry with a reason. Both are held by
`tests/Feature/Security/RouteCountersTest.php`.

## Rejected alternatives

- One named limiter per route in a table: the same effect, with a second place that has to be kept in step with the
  route files.
- Keeping the shared counter and raising the limits: loosens the sensitive routes.

## Revisit when

A route needs a limit keyed by something other than the person or the address.
