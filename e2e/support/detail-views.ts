// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { connectionEdit } from './artboards/connection-edit';
import { connectionEditExternal } from './artboards/connection-edit-external';
import { connectionEditPhone } from './artboards/connection-edit-phone';
import { connectionEditSyncthing } from './artboards/connection-edit-syncthing';
import { boardExpect, without } from './views';
import type { ArtboardState, GatedView } from './views';

/**
 * The detail pages of a connection, one view for each artboard. They are not part of `gatedViews`: a page needs a
 * connection that e2e/connections.spec.ts makes and removes again, so that spec runs the gate and the states. The
 * binding guard (e2e/support/bindings.ts) compares these views element by element with their artboards.
 */
export type DetailView = Pick<
    GatedView,
    'name' | 'path' | 'as' | 'artboard' | 'viewport' | 'expect'
> & {
    /** Puts the freshly opened page into a state of the artboard; one for every state in `expect.states`. */
    states: Partial<Record<ArtboardState, (page: Page) => Promise<void>>>;
};

const sonarr = {
    path: '/admin/connections/sonarr-hd',
    as: 'operator' as const,
};

async function sonarrFilled(page: Page): Promise<void> {
    await expect(
        page.getByRole('textbox', { name: 'Anzeigename' }),
    ).toHaveValue('Sonarr HD');
}

/** A test that fails, said in words. */
async function failedTest(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Verbindung testen' }).click();
    await expect(page.getByRole('status')).toContainText('Nicht erreichbar', {
        timeout: 20_000,
    });
}

/** An external address with credentials in it is refused. */
async function refusedAddress(page: Page): Promise<void> {
    await page
        .getByRole('textbox', {
            name: 'Externe Adresse (zum Öffnen im Browser)',
        })
        .fill('https://user:pass@sonarr.example.invalid');
    await page.getByRole('button', { name: 'Speichern', exact: true }).click();
    await expect(
        page.getByText('ohne Nutzernamen, Kennwort und Fragment'),
    ).toBeVisible();
}

// A Sonarr is always asked by the central instance, so the part "Ausführungsort" of Connection-Edit.dc.html is not
// on its page (e2e/support/bindings.ts names the Syncthing page, which has it).
const sonarrBoard = boardExpect(connectionEdit);
const syncthingBoard = boardExpect(connectionEditSyncthing);

export const detailViews: DetailView[] = [
    {
        ...sonarr,
        name: 'Connection detail',
        artboard: connectionEdit.artboard,
        viewport: 'desktop',
        expect: {
            headings: sonarrBoard.headings,
            controls: [
                ...without(sonarrBoard.controls, [
                    'group:Ausführungsort',
                    'radio:Zentrale',
                    'radio:Über Satellit Keller',
                ]),
                'link:Zurück zu Verbindungen',
            ],
            states: ['filled'],
        },
        states: {
            filled: async (page) => {
                await sonarrFilled(page);
                await expect(
                    page.getByRole('radiogroup', { name: 'Ausführungsort' }),
                ).toHaveCount(0);
            },
        },
    },
    {
        ...sonarr,
        name: 'Connection detail (external address)',
        artboard: connectionEditExternal.artboard,
        viewport: 'desktop',
        expect: boardExpect(connectionEditExternal),
        states: { filled: sonarrFilled, error: refusedAddress },
    },
    {
        ...sonarr,
        name: 'Connection detail (phone)',
        artboard: connectionEditPhone.artboard,
        viewport: 'phone',
        expect: boardExpect(connectionEditPhone),
        states: { filled: sonarrFilled, error: failedTest },
    },
    {
        name: 'Connection detail (Syncthing)',
        path: '/admin/connections/syncthing-keller',
        as: 'operator',
        artboard: connectionEditSyncthing.artboard,
        // Beyond the board (README of the designs): who sees the link, the way back, the stored key, asking again.
        expect: {
            headings: [...syncthingBoard.headings, 'Wer sieht den Link?'],
            controls: [
                ...syncthingBoard.controls,
                'link:Zurück zu Verbindungen',
                'button:Ersetzen',
                'button:Erneut abfragen',
            ],
            states: ['filled'],
        },
        states: {
            filled: async (page) => {
                // An instance that never answers is said in words.
                await expect(
                    page.getByText('Die Ordner ließen sich nicht lesen'),
                ).toBeVisible({ timeout: 20_000 });
            },
        },
    },
];

/** The views of one page at one kind of width. */
export function detailViewsFor(
    path: string,
    width: 'desktop' | 'phone',
): DetailView[] {
    return detailViews.filter(
        (view) =>
            view.path === path &&
            (view.viewport === undefined || view.viewport === width),
    );
}

/** What the gate asks of the page at this kind of width: everything its views expect. */
export function detailGate(
    path: string,
    width: 'desktop' | 'phone',
): Pick<GatedView, 'name' | 'path' | 'as' | 'expect'> {
    const views = detailViewsFor(path, width);

    return {
        name: views[0].name,
        path,
        as: views[0].as,
        expect: {
            headings: [...new Set(views.flatMap((v) => v.expect.headings))],
            controls: [...new Set(views.flatMap((v) => v.expect.controls))],
            states: [],
        },
    };
}
