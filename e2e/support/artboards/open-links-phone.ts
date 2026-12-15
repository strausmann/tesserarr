// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const openLinksPhone: ArtboardSpec = {
    artboard: 'Open-Links-Phone.dc.html',
    title: 'Öffnen-Links, Handy',
    viewport: 'phone',
    expect: {
        headings: [
            'Verbindungsliste',
            'Verbindung: Feld Externe Adresse',
            'Freundesicht',
            'Katalog: Plex-Bibliothek',
        ],
        controls: [],
        states: ['filled'],
    },
};
