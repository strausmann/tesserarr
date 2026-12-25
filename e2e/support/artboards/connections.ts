// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const connections: ArtboardSpec = {
    artboard: 'Connections.dc.html',
    title: 'Verbindungen (Übersicht)',
    viewport: 'desktop',
    expect: {
        // The cards by kind; the kinds the board marks as a preview of 0.2.0 are left out.
        headings: [
            'Verbindungen',
            'Verbindungen nach Art',
            'Plex',
            'Sonarr',
            'Radarr',
            'Prowlarr',
            'Syncthing',
        ],
        controls: ['button:+ Sonarr hinzufügen'],
        states: ['filled'],
    },
    // Adding opens a page of its own, so it is a link.
    pageNames: { 'button:+ Sonarr hinzufügen': 'link:+ Sonarr hinzufügen' },
};
