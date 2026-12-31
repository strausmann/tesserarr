<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0032: What the browser keeps follows APP_URL, and an answer tells no more than the permission allows

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** 0016, 0021, 0023

## Context

The browser keeps pages and cookies, and answers to requests can tell whether something exists. Behind a proxy the
application does not trust, a request over https arrives as http.

## Decision

1. Cookies are `Secure` when `APP_URL` is https, whatever the request looks like; the session cookie and the one of
   "remember me" then have the `__Host-` prefix where their attributes allow it. `SESSION_SECURE_COOKIE` overrides. The
   self-test reports a request for that host that arrived as http.
2. No page is stored (`no-store`). Where the browser can encrypt (https or localhost), the history entry of a page of
   an account is encrypted. Every answer names its account. A tab drops its key when the server answered for another
   account, another tab heard of one, a live channel is refused, or the idle time of the sign-in has passed; a page (document or answer) asked for before the browser heard of another account is loaded again (the document that comes of that is not); only
   times of the browser are compared, and a noted time ahead of its clock counts as none. A
   restored document that shows an account is loaded again. Over plain http the client shows no kept page, and encryption is never asked there.
3. A route asks its permission before it looks up the record it names, so a missing and a forbidden record answer alike.
4. The audit log keeps an account as its ID; names are looked up when it is shown.
5. The API allows no cross-origin calls; a socket is accepted from an origin that matches scheme, host and port.

## Rejected alternatives

- `Secure` from the request's scheme: a proxy that is not trusted would get cookies sent over http.
- Encrypting history everywhere: over plain http the client cannot and stops at the first visit.
- Rewriting old audit entries: the log is append-only (0021).

## Consequences

Sessions and "remember me" of an https installation end once. Such an installation must be opened over https. The
browser keeps the ID of the last account in local storage. A tab that hears nothing keeps its pages for Back until the
idle time has passed.

## Enforced by

`tests/Feature/Security/SessionCookieTest.php`, `RememberCookieTest.php`, `HistoryProtectionTest.php`, `RouteModelAnswersTest.php`,
`CorsTest.php`, `resources/js/lib/history-guard.test.ts`, `e2e/history.spec.ts`.

## Revisit when

Browsers can encrypt history without a secure context, or the interface is served to another origin.
