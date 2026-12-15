// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const connectionsOpen: ArtboardSpec = {
    artboard: 'Connections-Open.dc.html',
    title: 'Verbindungen mit Öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Verbindungen', 'Plex', 'Sonarr', 'Radarr', 'Syncthing'],
        controls: [],
        states: ['filled'],
    },
};
