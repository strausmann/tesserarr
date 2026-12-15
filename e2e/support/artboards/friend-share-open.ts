// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const friendShareOpen: ArtboardSpec = {
    artboard: 'Friend-Share-OpenInPlex.dc.html',
    title: 'Freundesicht: In Plex öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Startseite', 'Meine Freigaben'],
        controls: [],
        states: ['filled'],
    },
};
