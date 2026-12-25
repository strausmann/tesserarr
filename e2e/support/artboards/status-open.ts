// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { opensInNewTab } from './spec';
import type { ArtboardSpec } from './spec';

// The board's table of connections: one link per service with an address (Radarr has none).
const links = [
    'link:Plex Wohnzimmer öffnen',
    'link:Sonarr HD öffnen',
    'link:Syncthing Keller öffnen',
];

export const statusOpen: ArtboardSpec = {
    artboard: 'Status-Open.dc.html',
    title: 'Status mit Öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Status', 'Verbindungen'],
        controls: links,
        states: ['filled'],
    },
    // The page is the one of Status.dc.html and keeps its headings.
    pageNames: {
        Status: 'Status und Verbindungen',
        Verbindungen: 'Dienste',
        ...opensInNewTab(links),
    },
};
