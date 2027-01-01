<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0044: A request body is read only within its limit, and no input is kept for a refused form

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0031](0031-stored-secrets-stay-with-their-target.md)

## Decision

1. 64 KiB is the limit of every path and method. A larger one is declared on the route (`limit.body`) and listed in
   the route inventory.
2. No middleware that reads or decodes the body runs before the limit.
3. A JSON body above 64 KiB is decoded only behind its route's sign-in check, throttle and permission check: by the
   limit of the route, or by the confirmation before it resolves the form request. A declared length above 64 KiB is
   judged without reading. A route about the account's own data has no permission to check.
4. A failed validation puts its messages into the session and none of the input.
5. A request address is at most 8 KiB, a `Referer` at most 2 KiB, because the session keeps them.
6. A body sent as JSON that is no object or list of valid JSON is refused with 400 on every path; an empty body is one
   without fields. A body above 64 KiB is also refused when it nests deeper than 32 levels or holds more than 20,000
   objects and lists or 100,000 entries.

## Context

The framework decodes a JSON body while it captures the request and walks the whole input before it routes, so a large
body was expensive for anyone on any path. A refused form wrote every field into the session.

## Rejected alternatives

- Limits per path in the web server: a second list that drifts from the routes.
- A list of fields never to flash: every new field would be kept until someone names it.

## Consequences

A route that takes more than 64 KiB needs a sign-in check and an entry in the inventory. A page has to keep what was
typed itself, as the Inertia forms do.

## Enforced by

`tests/Feature/Security/BodyLimitOrderTest.php`, `tests/Feature/Security/SessionSizeTest.php`,
`tests/Feature/Security/RefusedBodyTest.php`,
`tests/Feature/Security/RouteInventoryTest.php`.

## Revisit when

A route without a sign-in has to take more than 64 KiB, or a page without Inertia needs its input back.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
