// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './spec';

export const settingsGeneralPhone: ArtboardSpec = {
    artboard: 'Settings-General-Phone.dc.html',
    title: 'Einstellungen: Allgemein (Handy)',
    viewport: 'phone',
    expect: {
        headings: [
            'Allgemein',
            'Instanz',
            'Region',
            'Darstellung und Vorgaben',
            'Über die Umgebung gesetzt',
        ],
        controls: [
            'textbox:Anzeigename',
            'textbox:Gültigkeit neuer Einladungen (Tage)',
            'textbox:Aufbewahrung des Protokolls (Tage)',
            'button:Speichern',
            'button:Verwerfen',
        ],
        states: ['filled'],
    },
    // No view takes this spec yet: the phone artboards are not wired to a view,
    // the page of the desktop artboard serves every width. Its deliberate
    // addition (`backups.keep`, issue #174, docs/designs/0.1.0/README.md) is in
    // `additions` of settings-general.ts, where the view reads it. A view that
    // takes this spec lists the same control here.
};
