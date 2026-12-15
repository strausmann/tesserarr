<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Plex Web link formats

Measured by the maintainer on 15 December 2026 against a real Plex server, signed in at plex.tv. Identifiers are left
out: `<machine-id>` is the server's `machineIdentifier`, `<section-key>` the key of a library.

| Variant | Form | Result |
|---|---|---|
| Library | `https://app.plex.tv/desktop/#!/media/<machine-id>/com.plexapp.plugins.library?source=<section-key>` | opens the library |
| Library, hubs | `…#!/server/<machine-id>/hubs?source=<section-key>&pivot=recommended` | does not work, rejected |
| Library, sections | `…#!/server/<machine-id>/library/sections/<section-key>?pivot=library` | does not work, rejected |
| Title (0.2.0) | `https://app.plex.tv/desktop#!/server/<machine-id>/details?key=%2Flibrary%2Fmetadata%2F<rating-key>` | form used by Overseerr; not measured here |

The two accepted forms differ in one slash (`desktop/#!` for the library, `desktop#!` for the title);
`PlexWebLinkTest` pins both exactly. Plex decides who may open a link: it works for people signed in at plex.tv who may use
the server. Task 25 checks the library link live.
