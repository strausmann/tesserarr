// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const connectionEditExternal: ArtboardSpec = {
    artboard: 'Connection-Edit-External.dc.html',
    title: 'Verbindung bearbeiten: Externe Adresse',
    viewport: 'desktop',
    expect: {
        headings: ['Sonarr HD', 'Wer sieht den Link?'],
        controls: [
            'textbox:Anzeigename',
            'textbox:Externe Adresse (zum Öffnen im Browser)',
            'button:Speichern',
            'button:Verbindung testen',
        ],
        states: ['filled', 'error'],
    },
};
