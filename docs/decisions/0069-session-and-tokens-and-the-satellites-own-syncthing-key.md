<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0069: Session for the interface, tokens for other systems; a satellite keeps its own Syncthing key

- **Status:** proposed
- **Date:** 2027-01-02
- **Deciders:** maintainer
- **Applies to:** `routes/`, the token and session paths, API tokens, connections, satellites
- **Supersedes:** none
- **Supersedes on acceptance:** [ADR-0007](0007-session-for-the-interface-tokens-for-other-systems.md)
- **Superseded by:** none
- **Related:** [ADR-0016](0016-single-authorization-function.md),
  [ADR-0070](0070-satellite-pull-model-with-registration-in-the-interface.md)

## Decision

1. The central instance keeps the credentials of the other systems it calls itself (media server, Syncthing, arr apps).
   The browser gets only a session cookie: `HttpOnly`, `Secure` over HTTPS, `SameSite`.
2. A Syncthing next to a satellite is asked by the satellite with a key that stays on the satellite. It sends that key
   only to the one address in its own settings, and the central instance never receives it.
3. There are two path prefixes: `/api/v1/app/*` and the pages for the web interface (session), `/api/v1/*` for other
   systems (token). Each prefix has exactly one authentication check, without a shared branch.
4. The token path never reads the session cookie, and the session path refuses a token. Tests prove both.
5. The session path has Laravel's CSRF token on top of `SameSite`. The token path has no CSRF check: a browser never
   sends an `Authorization` header by itself.
6. A user's token carries a selection from the one permission catalogue and can do no more than its owner. The presets
   are "arr connection" and "create invitations". A satellite's token is made with the satellite and carries exactly
   `satellite.execute`.
7. Every permission decision goes through one function (ADR-0016).

## Context

People in a browser and other systems use Tesserarr. One endpoint that accepts a cookie and a token needs a branch, and
an error there opens one path with the credential of the other.

## Rejected alternatives

- One endpoint for cookie and token.
- A CSRF check on the token path: it would tie that path to browser state and lock the arr apps out.

## Consequences

Credentials of other systems never reach the browser. A server-side flaw in the central instance reaches the
credentials it keeps; the key of a satellite's Syncthing is not among them.

## Enforced by

`tests/Feature/Security/PathSeparationTest.php`, `tests/Feature/Tokens/`, `tests/Unit/Satellites/SyncthingCheckTest.php`.

## Revisit when

Another kind of caller needs access.

## References

- `website/src/content/docs/admin/connections.md`, `website/src/content/docs/install/satellite.md`
