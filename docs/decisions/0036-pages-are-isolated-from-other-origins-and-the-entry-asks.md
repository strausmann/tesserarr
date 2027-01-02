<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0036: Pages are isolated from other origins, and the header entry asks before it changes an account

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0010](0010-forward-auth-as-a-second-entry-path.md),
  [ADR-0023](0023-security-headers-and-an-enforced-content-security-policy.md)

## Decision

1. Every answer of the application carries `Cross-Origin-Resource-Policy: same-origin`. What Caddy answers itself
   (public files) does not.
2. Every page carries `Cross-Origin-Opener-Policy: same-origin` where a browser honours it: https by `APP_URL` or by
   the request, and localhost.
3. The proxy forwards to Reverb exactly `/app/<app key>`, judged on the request line as it was sent. Everything else
   under `/app` answers 404.
4. `GET /auth/header` never changes the account of a signed-in session. Where the portal names another account, or a
   held invitation would make one, the person confirms with a POST under forgery protection.

## Context

ADR-0023 left COOP and CORP to be revisited. Every provider sign-in is a navigation of the whole window and every
window the interface opens has `noopener`, so the strictest values break nothing.

## Rejected alternatives

- `same-origin-allow-popups`: no window of the interface needs its opener.
- Deciding by `Sec-Fetch-Site` alone: a browser may send none, and a person following a link should be asked as well.

## Consequences

A feature that needs `window.opener`, or another origin that loads an answer, needs a new ADR. The sentence in the
rejected alternatives of ADR-0023 that nothing needs COOP and CORP is outdated by this record; ADR-0023 stays.

## Enforced by

`tests/Feature/Security/OriginIsolationTest.php`, `tests/Feature/Auth/HeaderSwitchTest.php`,
`scripts/smoke/runtime.sh`, `e2e/origin-isolation.spec.ts`.

## Revisit when

A sign-in needs a popup that reports back to its opener.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
