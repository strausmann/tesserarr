// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const catalogPlexOpen: ArtboardSpec = {
    artboard: 'Catalog-PlexLibrary-Open.dc.html',
    title: 'Katalog: Plex-Bibliothek öffnen',
    viewport: 'desktop',
    expect: {
        headings: [
            'Katalog',
            'Plex-Bibliotheken',
            'Plex Wohnzimmer',
            'Plex Medien-NAS',
        ],
        controls: [],
        states: ['filled'],
    },
};
