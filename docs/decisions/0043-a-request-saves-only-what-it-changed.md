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
   under a new id either, and the answer names no session. For 60 seconds the same holds for a request that arrives
   with the id of a destroyed session and stays on it.
3. Sessions are rows of the sessions table; the application does not start with another store (`array` only with
   `APP_ENV=local` or in tests). A row is written only while it still carries what was read, and read again otherwise.
   A new id deletes the old row in one statement, and only what that delete returned goes along. No lock.
4. A value that works once is claimed with an atomic add in the shared cache, after it was checked against what the
   request brought, for at least as long as it would count (passkey challenge, OIDC state, Plex approval and PIN,
   confirmation proof and flow, upstream bootstrap). The cache of these claims may be the database or Redis.

## Rejected alternatives

- Other session stores with a lock and notes about destroyed sessions: a second, weaker way that nothing documents.
- Session blocking: the lock expires during requests that wait for other services, and waiting requests hold threads.
- Keeping challenges and proofs outside the session: every other session value would stay exposed, two challenges
  live in the passkey package, and the ends of a session would have to be built a second time.

## Consequences

Where two requests change the same value, the later save wins. A row that changes under every try for a second is
left as it is: the request answers as usual, its session changes are lost and the loss is reported. A save reads the
session once more. The merge replaces
`Store::save` and `StartSession`'s order, so a framework update has to be read against it.

## Enforced by

`tests/Feature/Security/SessionSaveTest.php`, `tests/Feature/Security/SessionSaveRulesTest.php` (with the hashes of
the framework methods), `tests/Feature/Security/SingleUseTest.php`, `tests/Unit/Session/SessionMergeTest.php`,
`tests/Concurrency/SessionSaveRaceTest.php`, `tests/Feature/Runtime/RequiredSessionTest.php`.

## Revisit when

A new map or a new part of the sign-in state is put into the session, or the framework merges on save itself.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
