// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { opensInNewTab } from './spec';
import type { ArtboardSpec } from './spec';

// The board draws one icon link per service that has an address. Its second Sonarr (a long name, its link only
// "Öffnen") is the board's worst case and no element of its own.
const links = [
    'link:Plex Wohnzimmer öffnen',
    'link:Plex Medien-NAS öffnen',
    'link:Sonarr HD öffnen',
    'link:Syncthing Keller öffnen',
];

export const connectionsOpen: ArtboardSpec = {
    artboard: 'Connections-Open.dc.html',
    title: 'Verbindungen mit Öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Verbindungen', 'Plex', 'Sonarr', 'Radarr', 'Syncthing'],
        controls: links,
        states: ['filled'],
    },
    pageNames: opensInNewTab(links),
};
