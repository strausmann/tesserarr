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
4. A key holds no address and no name in plain text, and no plain hash of an address either: an IPv4 address has only
   2^32 values, so every SHA-1, MD5 or SHA-256 of one can be tried back. A source address is keyed as an HMAC with the
   key of the blind index (`App\Http\Throttle\AddressKey`), everywhere a key is made from one:
   - a numeric limit of a guest: the alias `throttle` is `App\Http\Throttle\AddressThrottle`, the framework's
     middleware with one changed method (the signature of a request without a person). Limits, headers, answer and the
     key of a signed-in person (SHA-1 of the account id, no address in it) are the framework's;
   - a named limiter: its `by()` is built with `AddressKey::of()`; the framework hashes that once more;
   - the limits the code keeps itself (the sign-in per account and address, the token path per address, the lock of
     the satellite routes).
   The address is put in one form first: an IPv4-mapped IPv6 address and an address of the NAT64 prefix (`64:ff9b::/96`)
   are the IPv4 address inside them, a zone identifier is cut off, and the spelling does not matter. EVERY IPv6 address
   (public, unique local, link-local; only the loopback `::1` stays whole) counts as the network of its first 64 bits,
   because a device chooses the lower 64 bits freely, on a LAN as on the internet (privacy extensions, its own choice),
   so a limit per full address would be none against guessing. There is no exception for a private range or for an
   overlay and no setting: an exception would let one device take a fresh counter by choosing another address. (Nothing
   in the application did this before.) A rotation of the blind index key starts these counters over, which costs the
   window they had left. The audit entry of a satellite lock names the address on purpose, for the operator.
   Consequence, accepted: the machines of a home network, a site or an overlay (a mesh VPN gives its peers one prefix)
   that share one IPv6 prefix count as ONE source, as IPv4 behind a NAT does, also on the token path (600 a minute for
   all of them) and for the sign-in (30 a minute). A satellite makes about 14 requests a minute when idle (a heartbeat
   every 30 s, a job request every 5 s), so about 40 satellites behind one prefix stay under 600 a minute; indexing adds
   its batches. The operator documentation says so (`install/reverse-proxy`, EN and DE).
5. The e2e sign-in empties the numeric counters of the account (`RouteCounters::clearFor`: every counter name and the
   bare key), so specs that share an account do not use up each other's limits. The named limiters that are kept per
   account (`confirmation-guess`, `mfa-challenge`) are not emptied: their budget is the guess budget of a factor, and a
   spec that exhausts it on purpose starts a new account. Production keeps its limits.
6. A 429 is told once and in one way (`lib/throttled.ts`), with the wait from `Retry-After` ("in about 40 seconds", "in
   about 20 minutes", "in about 2 hours"; neutral without the header, and from a day on or for a value that makes no
   sense), in English and German:
   - the session API (`appFetch`) and Inertia visits and forms toast it, and Inertia's modal error page is cancelled;
   - a flow with a place of its own for a message (the confirmation dialog, the second factors, the passkey client)
     reads the same text and shows it there, asking `inlineFetch` not to toast: one message per action;
   - a caller that gets a 429 reports no fault of its own and does not retry at once;
   - a test refuses a raw `fetch` in `resources/js` outside `appFetch` (also as `window.fetch`, `globalThis.fetch` and
     `self.fetch`; a request a library sends itself is not seen), and a test refuses a layout that app.ts hands out
     with no toaster in it or in what it builds on (the layouts are read from app.ts).

## Consequences

A new limited route needs a counter name; a shared one needs an entry with a reason. The limit of every route is held
in a table (`tests/Feature/Security/RouteCountersTest.php`), both the number of requests and the minutes they are
counted for, and the numbers of every named limiter are held beside it: a limit that is dropped, loosened (also to
`throttle:6,0`) or moved, a limit that comes from a middleware group, a throttle without a counter name, a throttle that
does not run as `AddressThrottle` and a sensitive route without a limit all fail it. The routes are read as the router
resolves them, not as the route file wrote them.

The session-wide password confirmation is switched off: Fortify's store (`POST user/confirm-password`) looks the account
up by a column this application's users table does not have, so it answered 500, and the fresh proof of a sensitive
action (`ConfirmationProof`) replaced it. The POST answers 404 and its page (`GET user/confirm-password`, with the
passkey component only that page used) is gone.

## Rejected alternatives

- One named limiter per route in a table: the same effect, with a second place that has to be kept in step with the
  route files.
- Keeping the shared counter and raising the limits: loosens the sensitive routes.

## Revisit when

A route needs a limit keyed by something other than the person or the address.
