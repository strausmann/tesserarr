<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0019: A friend's Plex link opens the library

- **Status:** accepted
- **Date:** 2026-12-15
- **Supersedes:** [ADR-0018](0018-external-address-and-plex-web-links.md)
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0016](0016-single-authorization-function.md)

## Context

ADR-0018 decided the external address of a connection and the Plex Web links. Its point 5 let a friend's link lead to
Plex home only. That contradicts the operator's product decision of 15 December 2026: a share made from a Plex library
links to the whole library; Plex decides who may open it.

## Decision

1. `connections.external_url` is optional and display only: no probe, test, indexing or job reads it.
2. It is `http` or `https`, at most 2048 characters, without user information or fragment. It reaches a page only through
   `ConnectionLinks` (right `connections.view`), on exactly three pages: connection list, connection page, status page.
   A friend, a token owner without that right and the token API never receive it.
3. Plex links go through `app.plex.tv` with the server's `machineIdentifier` (40 hex characters), read from the
   authenticated probe and stored in `connections.machine_identifier`; cleared when the address changes; anything else is
   discarded.
4. Catalogue libraries carry `web_url`. A share made from a Plex library carries `plex_url`: the library link
   (`desktop/#!/media/<id>/com.plexapp.plugins.library?source=<key>`), shown to everyone the grant gate shows the share.
   Until the identifier is read it is the opening page `https://app.plex.tv/desktop/`, worded "Open Plex".
5. The link contains the identifier and library key, never an address of the server.

## Rejected alternatives

- Plex home for friends: contradicts the product decision, and the key is not a secret Plex relies on.
- Using the external address for probes: it would make a display field security relevant.

## Consequences

A friend learns the server identifier and library key through the link; access stays with Plex.

## Enforced by

`ExternalLinkLeakTest`, `ExternalAddressNeverQueriedTest`, `MachineIdentifierTest`, `FriendPlexLinkTest`.

## Revisit when

Plex changes the Plex Web link format.

## References

Task 22c, issue 255, pull request 259.
