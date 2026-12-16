// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

// Task 22b. The artboard shows the proposals of a Plex server with its rows; a Plex server must answer for them, so
// the view is covered by e2e/plex-import.spec.ts and not gated with the empty instance of the view table.
export const mediaShareFromPlexPhone: ArtboardSpec = {
    artboard: 'MediaShare-FromPlex-Phone.dc.html',
    title: 'Medienfreigabe aus Plex übernehmen (Handy)',
    viewport: 'phone',
    expect: {
        headings: ['Medienfreigabe hinzufügen'],
        controls: [],
        states: ['filled'],
    },
};
