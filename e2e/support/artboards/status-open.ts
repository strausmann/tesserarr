// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const statusOpen: ArtboardSpec = {
    artboard: 'Status-Open.dc.html',
    title: 'Status mit Öffnen',
    viewport: 'desktop',
    expect: {
        headings: ['Status', 'Verbindungen'],
        controls: [],
        states: ['filled'],
    },
};
