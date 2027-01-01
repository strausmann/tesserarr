<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0047: What one visitor or account can make the server keep is bounded

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0037](0037-a-recovery-switches-off-the-other-ways-to-sign-in.md),
  [ADR-0043](0043-a-request-saves-only-what-it-changed.md)

## Decision

1. One address starts at most 600 sessions a minute (`429` beyond). Every request that finds nothing stored counts;
   a request with a live session never does.
2. A visitor's previous address is kept without its query. The page to open after a sign-in keeps its query only while
   the whole address is at most 2 KiB.
3. An account holds at most 100 tokens that work and 20 passkeys that work. Revoking always works. A recovery is not
   held to the passkey limit, because it switches the old ones off (ADR-0037); switching one on again is.
4. An invitation is deleted 90 days after it ended. The one an account came from stays, and so does the newest access
   invitation that was not revoked. The audit log keeps the events.

## Context

Rows were created without a bound: a session for every request without one, tokens and passkeys as often as somebody
asked, and ended invitations forever.

## Rejected alternatives

- Serving a page beyond the session limit without storing a session: its forms and the sign-in would fail the CSRF
  check.
- A lower session limit such as 120 a minute: visitors behind a proxy that is not trusted share one address.
- Counting only requests without a cookie: a repeated cookie of an ended session starts new ones.

## Consequences

At most 36,000 new sessions per address and hour. Somebody who shares an address with others can use up its limit; new
visitors then wait, signed-in ones do not. Naming the proxy as trusted separates them.

## Enforced by

`tests/Feature/Security/GrowthLimitsTest.php`, `tests/Feature/Auth/FirstPasskeyTest.php`.

## Revisit when

The session limit locks out real visitors, an account needs more tokens or passkeys, or an ended invitation is needed
after 90 days.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#353](https://github.com/strausmann/tesserarr/pull/353)
