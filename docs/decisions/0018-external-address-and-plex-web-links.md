<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0018: External address of a connection and Plex Web links

- **Status:** superseded by 0019
- **Date:** 2026-12-15
- **Supersedes:** none
- **Superseded by:** [ADR-0019](0019-friend-plex-link-opens-the-library.md)
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0016](0016-single-authorization-function.md)

## Context

Operators want a link from Tesserarr to the web page of Sonarr, Radarr, Prowlarr, Syncthing and Plex. The address
Tesserarr queries (often internal) is not the one a browser uses. Friends need a way into Plex for a share that was made
from a Plex library, without learning any address of the server.

## Decision

1. `connections.external_url` is optional and **display only**: no probe, test, indexing or job reads it
   (`ExternalAddressNeverQueriedTest`).
2. It is `http` or `https`, at most 2048 characters, without user information or fragment; a path and a query are
   allowed. It is hidden on the model and reaches a page only through `ConnectionLinks`, which asks the gate for
   `connections.view`. It appears on exactly three pages: connection list, connection page, status page.
3. A friend, a token owner without `connections.view` and the token API never receive it (`ExternalLinkLeakTest`).
4. Plex links go through `app.plex.tv` with the server's `machineIdentifier` (40 hex characters), read from the
   authenticated probe and stored in `connections.machine_identifier`. It is cleared when the address changes. A value
   that is not 40 hex characters is discarded.
5. Libraries get `web_url` (catalogue, `catalog.view_all`); a share made from a Plex library gets `plex_url`, a link to
   Plex home, so a friend gets no library key.

## Rejected alternatives

- Using the external address for probes: it would make a display field security relevant.
- Showing the link to friends: it would disclose the operator's address.
- Reading the identifier unauthenticated (`/identity`): the authenticated root answers the same fact and is already read.

## Consequences

A Plex connection shows no library link until its first successful test after an address change. The part of the link
that depends on the media share binding (task 22b) shows nothing while no binding exists.

## Enforced by

`ExternalLinkLeakTest`, `ExternalAddressNeverQueriedTest`, `MachineIdentifierTest`, `FriendPlexLinkTest`.

## Revisit when

Plex changes the Plex Web link format, or a friend-facing library link becomes wanted.

## References

Task 22c, issue 255.
