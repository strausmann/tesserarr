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
   token (the token page and a satellite registration), redeeming an invitation, the fresh proof
   for a sensitive action, the passkey step of the sign-in, connecting the mail account, tests of a connection. Spreading
   requests over such routes does not stretch the budget.
4. A key holds no address and no name in plain text. The framework hashes the identity of a numeric limit (SHA-1 of the
   id, or of the domain and address for a guest) and the counter name is a fixed route name. The limits the code keeps
   itself (the sign-in per account and address, the token path per address, the lock of the satellite routes) key an
   address as an HMAC with the key of the blind index (`App\Http\Throttle\AddressKey`), not as a plain hash: an IPv4
   address has only 2^32 values. The audit entry of a satellite lock names the address on purpose, for the operator.
5. The e2e sign-in empties the numeric counters of the account (`RouteCounters::clearFor`: every counter name and the
   bare key), so specs that share an account do not use up each other's limits. The named limiters that are kept per
   account (`confirmation-guess`, `mfa-challenge`) are not emptied: their budget is the guess budget of a factor, and a
   spec that exhausts it on purpose starts a new account. Production keeps its limits.
6. A 429 is told once and in one way (`lib/throttled.ts`), with the wait from `Retry-After` ("in about 40 seconds", "in
   about 20 minutes"; neutral without the header), in English and German:
   - the session API (`appFetch`) and Inertia visits and forms toast it, and Inertia's modal error page is cancelled;
   - a flow with a place of its own for a message (the confirmation dialog, the second factors, the passkey client)
     reads the same text and shows it there, asking `inlineFetch` not to toast: one message per action;
   - a caller that gets a 429 reports no fault of its own and does not retry at once;
   - a test refuses a raw `fetch` anywhere in `resources/js` outside `appFetch`, and a layout without a toaster.

## Consequences

A new limited route needs a counter name; a shared one needs an entry with a reason. The limit of every route is held
in a table (`tests/Feature/Security/RouteCountersTest.php`): a limit that is dropped, loosened or moved, a limit that
comes from a middleware group, a throttle without a counter name and a sensitive route without a limit all fail it.
The routes are read as the router resolves them, not as the route file wrote them.

The session-wide password confirmation (`POST user/confirm-password`) is switched off (404): Fortify's store looks the
account up by a column this application's users table does not have, so it answered 500, and the fresh proof of a
sensitive action (`ConfirmationProof`) replaced it.

## Rejected alternatives

- One named limiter per route in a table: the same effect, with a second place that has to be kept in step with the
  route files.
- Keeping the shared counter and raising the limits: loosens the sensitive routes.

## Revisit when

A route needs a limit keyed by something other than the person or the address.
