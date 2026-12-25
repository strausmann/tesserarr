// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const friendShareOpen: ArtboardSpec = {
    artboard: 'Friend-Share-OpenInPlex.dc.html',
    title: 'Freundesicht: In Plex öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Startseite', 'Meine Freigaben'],
        controls: ['link:In Plex öffnen'],
        states: ['filled'],
    },
    // The headings of this board are out of date: the maintainer decided for the wording of Friend-Home.dc.html (two
    // boards, one page). The link names its share and says that it opens a new tab.
    pageNames: {
        Startseite: 'Was mit dir geteilt wird',
        'Meine Freigaben': 'Deine Freigaben',
        'link:In Plex öffnen':
            'link:In Plex öffnen: Serien (öffnet in neuem Tab)',
    },
};
