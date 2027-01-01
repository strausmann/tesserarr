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
(the live reload beside a confirmation) removed its passkey challenge or proof, brought used values back, and with a
cache based store brought a signed-out session back (#34).

## Decision

1. A save reads the stored session again and merges only what the request changed since it loaded it. The sign-in
   state is one unit; named maps are merged entry by entry; every other key is one value. The list is in
   `App\Session\SessionMerge` and nowhere else.
2. A session that ended while a request ran (signed out, invalidated, new id, deleted) is not written again, not
   under a new id either, and the answer names no session. For 60 seconds the same holds for a request that arrives
   with the id of a destroyed session and stays on it.
3. The sessions table is written only while the row still carries what was read, and read again otherwise, without
   a lock. A cache based handler takes a lock, waiting at most one second; without it a request that changed nothing
   writes nothing, one that did still merges, and a destroyed session is recognised by a note every destroy leaves.
   A destroyed id is not taken up again.
4. A value that works once is claimed with an atomic add in the shared cache, after it was checked against what the
   request brought, for at least as long as it would count (passkey challenge, OIDC state, Plex approval and PIN,
   confirmation proof and flow, upstream bootstrap).
5. A cookie session is the browser's copy and is not merged.

## Rejected alternatives

- Session blocking: the lock expires during requests that wait for other services, and waiting requests hold threads.
- Keeping challenges and proofs outside the session: every other session value would stay exposed, two challenges
  live in the passkey package, and the ends of a session would have to be built a second time.

## Consequences

Where two requests change the same value, the later save wins. A save reads the session once more. The merge replaces
`Store::save` and `StartSession`'s order, so a framework update has to be read against it.

## Enforced by

`tests/Feature/Security/SessionSaveTest.php`, `tests/Feature/Security/SessionSaveRulesTest.php` (with the hashes of
the framework methods), `tests/Feature/Security/SingleUseTest.php`, `tests/Unit/Session/SessionMergeTest.php`,
`tests/Concurrency/SessionSaveRaceTest.php`.

## Revisit when

A new map or a new part of the sign-in state is put into the session, or the framework merges on save itself.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
