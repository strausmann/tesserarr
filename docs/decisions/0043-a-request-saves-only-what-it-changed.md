<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0043: A request saves only what it changed in its session

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0030](0030-containing-an-account.md), [ADR-0035](0035-every-signed-in-write-checks-the-sign-in-under-its-row.md)

## Context

The framework writes a request's whole copy of the session back when it ends. A request that ran beside another one
(the live reload beside a confirmation) removed its passkey challenge or proof and brought used values back (#34).

## Decision

1. A save reads the stored session again and merges only what the request changed since it loaded it. The sign-in
   state is one unit; named maps are merged entry by entry; every other key is one value. The list is in
   `App\Session\SessionMerge` and nowhere else.
2. A session that ended while a request ran (signed out, invalidated, new id, deleted) is not written again, not
   under a new id either, and the answer names no session. A request that arrives within 60 seconds with the id of a
   destroyed session gets a new, empty one under a new id, with its token cookie. Sent in the background (a partial
   reload of Inertia, a request for JSON that is no sign-in; `App\Session\BackgroundRequest`), it is answered with
   409 before anything runs: no cookie, no sign-in of "remember me". The interface sends it once more.
3. Sessions are rows of the sessions table; the application does not start with another store (`array` only with
   `APP_ENV=local` or in tests). A row is written only while it still carries what was read, and read again otherwise.
   A new id deletes the old row in one statement, and only what that delete returned goes along. No lock.
4. A value that works once is claimed with an atomic add in the shared cache, after it was checked against what the
   request brought, for at least as long as it would count (passkey challenge, OIDC state, Plex approval and PIN,
   confirmation proof and flow, upstream bootstrap). The cache of these claims may be the database or Redis.
5. A background request sends the session and token cookies only when the id or the token changed, so an answer
   that arrives late cannot put an old one back. When they were last sent more than one session lifetime ago it sends
   them anyway, and cookies live two lifetimes: a page that only reloads is not signed out before its session ends on
   the server. The page to go back to is stored only up to 2 KiB.

## Rejected alternatives

- Other session stores with a lock and notes about destroyed sessions: a second, weaker way that nothing documents.
- Session blocking: the lock expires during requests that wait for other services, and waiting requests hold threads.
- Keeping challenges and proofs outside the session: every other session value would stay exposed, two challenges
  live in the passkey package, and the ends of a session would have to be built a second time.

## Consequences

Where two requests change the same value, the later save wins. A sign-out sent with the old id while a confirmation
changes it leaves the new session valid. A visit or form of Inertia is not a background request: with an id that has
just ended it is answered like a page load, also by "remember me". A browser keeps a cookie up to one lifetime longer
than its session lives. A row that changes under every try for a second is left as it is: the request answers as
usual, its session changes are lost and the loss is reported. A save reads the session once more. The merge replaces
`Store::save` and `StartSession`'s order, so a framework update has to be read against it.

## Enforced by

`tests/Feature/Security/SessionSaveTest.php`, `tests/Feature/Security/SessionSaveRulesTest.php` (with the hashes of
the framework methods), `tests/Feature/Security/SessionLateRequestTest.php`, `e2e/session-replaced.spec.ts`,
`tests/Feature/Security/SingleUseTest.php`, `tests/Unit/Session/SessionMergeTest.php`,
`tests/Concurrency/SessionSaveRaceTest.php`, `tests/Feature/Runtime/RequiredSessionTest.php`.

## Revisit when

A new map or a new part of the sign-in state is put into the session, or the framework merges on save itself.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
