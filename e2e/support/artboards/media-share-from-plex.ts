// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

// Task 22b. The board in its demo data: two Plex servers with their libraries and folders. The view fills the page
// with those servers (e2e/support/board-data.ts, showPlexProposals); e2e/plex-import.spec.ts walks the import against the
// Plex stub. What repeats per folder ("Pfad in Tesserarr", "Neu laden") is left out, as the format says.
export const mediaShareFromPlex: ArtboardSpec = {
    artboard: 'MediaShare-FromPlex.dc.html',
    title: 'Medienfreigabe aus Plex übernehmen',
    viewport: 'desktop',
    expect: {
        headings: [
            'Medienfreigabe hinzufügen',
            'Plex Wohnzimmer',
            'Plex Medien-NAS',
            'Filme',
            'Serien',
            'Musik',
            'Dokus',
            'Kinder',
        ],
        controls: [
            'button:Aus Plex übernehmen',
            'button:Von Hand',
            'checkbox:Ordner /data/media/movies übernehmen',
            'checkbox:Ordner /data/media/tv übernehmen',
            'checkbox:Ordner /mnt/music übernehmen',
            'checkbox:Ordner /data/media/docs übernehmen',
            'checkbox:Ordner /volume1/kids übernehmen',
            'checkbox:Pfad-Zuordnungen für den nächsten Import merken',
            'button:Freigaben anlegen',
        ],
        states: ['filled'],
    },
    // The source is a segmented choice (radios), and the button counts what is ticked: nothing yet.
    pageNames: {
        'button:Aus Plex übernehmen': 'radio:Aus Plex übernehmen',
        'button:Von Hand': 'radio:Von Hand',
        'button:Freigaben anlegen': 'button:0 Freigaben anlegen',
    },
};
