// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import { createSonarrHd, createSyncthingKeller } from './support/artboard';
import { connectionEdit } from './support/artboards/connection-edit';
import { connectionEditExternal } from './support/artboards/connection-edit-external';
import { connectionEditPhone } from './support/artboards/connection-edit-phone';
import { connectionEditSyncthing } from './support/artboards/connection-edit-syncthing';
import { asPage } from './support/artboards/spec';
import type { ArtboardSpec } from './support/artboards/spec';
import { assertUiGate, signInAs } from './support/gate';
import { gateViewports, themes } from './support/views';
import type { GatedView } from './support/views';

// The connections (task 19, Connection-Edit*.dc.html): create one through the form, open its detail page, test
// it (the address never answers: the state says so in words and not what the system said), keep the key out of
// the page, remove it after asking. The detail page passes the gate at every width, with the keyboard open
// on a short phone (field, list and main button stay in reach), in both themes.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

// What the boards draw, in the words of the page. A Sonarr is always asked by the central instance, so the part
// "Ausführungsort" of Connection-Edit.dc.html is not on its page (README of the designs); the walk below turns red
// when it appears.
const RUNS_AT = [
    'group:Ausführungsort',
    'radio:Zentrale',
    'radio:Über Satellit Keller',
];

/** The boards of one page together, plus what the page has beyond them. */
function expectationOf(
    boards: ArtboardSpec[],
    extra: { headings?: string[]; controls?: string[] } = {},
    drop: string[] = [],
): GatedView['expect'] {
    const headings = boards.flatMap((b) => asPage(b, b.expect.headings));
    const controls = boards.flatMap((b) =>
        asPage(
            b,
            b.expect.controls.filter((c) => !drop.includes(c)),
        ),
    );

    return {
        headings: [...new Set([...headings, ...(extra.headings ?? [])])],
        controls: [...new Set([...controls, ...(extra.controls ?? [])])],
        states: [],
    };
}

const sonarr = {
    name: 'Connection detail',
    path: '/admin/connections/sonarr-hd',
    as: 'operator' as const,
};
const desktopDetail = {
    ...sonarr,
    expect: expectationOf(
        [connectionEdit, connectionEditExternal],
        { controls: ['link:Zurück zu Verbindungen'] },
        RUNS_AT,
    ),
};
const phoneDetail = {
    ...sonarr,
    expect: expectationOf([connectionEditPhone]),
};

test('an operator creates, tests and removes a connection', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await createSonarrHd(page);

    // The key is never in the page, only that there is one.
    await expect(page.getByText('Hinterlegt am')).toBeVisible();
    expect(await page.content()).not.toContain('e2e-fixture-not-a-secret');

    // Saving anyway stored the real failure: the status is not "Noch nicht getestet".
    await expect(page.getByRole('status')).toContainText('Nicht erreichbar');

    await page.getByRole('button', { name: 'Verbindung testen' }).click();
    await expect(page.getByRole('status')).toContainText('Nicht erreichbar', {
        timeout: 20_000,
    });
    // A fixed class of error, not what the resolver said.
    await expect(page.getByRole('status')).not.toContainText('example.invalid');

    await page
        .getByRole('button', { name: 'Verbindung entfernen' })
        .first()
        .click();
    const dialog = page.getByRole('dialog', { name: 'Sonarr HD entfernen?' });
    await dialog.getByRole('button', { name: 'Jetzt entfernen' }).click();
    await expect(page).toHaveURL(/\/connections$/);
    await expect(page.getByRole('link', { name: /Sonarr HD/ })).toHaveCount(0);
});

// A phone is a touch screen, and Playwright sets touch per context: phone widths and the others run in a context each.
for (const touch of [true, false]) {
    test.describe(touch ? 'phone, touch' : 'tablet and desktop', () => {
        test.use({ hasTouch: touch, isMobile: touch });

        test('the detail page passes the gate at every width and theme', async ({
            page,
        }) => {
            // Up to ten runs of the gate (five viewports, two themes) in one test.
            test.setTimeout(180_000);
            await signInAs(page, 'operator');
            await createSonarrHd(page);

            const detail = touch ? phoneDetail : desktopDetail;
            for (const viewport of gateViewports.filter(
                (v) => v.touch === touch,
            )) {
                for (const theme of themes) {
                    await assertUiGate(page, detail, viewport, theme);
                }
            }

            // The boards' state "filled", and no "Ausführungsort" for a Sonarr.
            await page.goto('/admin/connections/sonarr-hd');
            await expect(
                page.getByRole('textbox', { name: 'Anzeigename' }),
            ).toHaveValue('Sonarr HD');
            await expect(
                page.getByRole('radiogroup', { name: 'Ausführungsort' }),
            ).toHaveCount(0);
            // Their state "error": a failed test (Phone), a refused external address (External).
            if (touch) {
                await page
                    .getByRole('button', { name: 'Verbindung testen' })
                    .click();
                await expect(page.getByRole('status')).toContainText(
                    'Nicht erreichbar',
                    { timeout: 20_000 },
                );
                await page.getByRole('button', { name: 'Ersetzen' }).click();
                await expect(page.getByLabel('API-Schlüssel')).toHaveAttribute(
                    'type',
                    'password',
                );
            } else {
                await page
                    .getByRole('textbox', {
                        name: 'Externe Adresse (zum Öffnen im Browser)',
                    })
                    .fill('https://user:pass@sonarr.example.invalid');
                await page
                    .getByRole('button', { name: 'Speichern', exact: true })
                    .click();
                await expect(
                    page.getByText('ohne Nutzernamen, Kennwort und Fragment'),
                ).toBeVisible();
            }

            await page.goto('/admin/connections/sonarr-hd');
            await page
                .getByRole('button', { name: 'Verbindung entfernen' })
                .first()
                .click();
            await page
                .getByRole('dialog')
                .getByRole('button', { name: 'Jetzt entfernen' })
                .click();
            await expect(page).toHaveURL(/\/connections$/);
        });
    });
}

// P14: the detail page of a Syncthing connection (Connection-Edit-Syncthing.dc.html): the folder list asks the instance in
// a request of its own, an instance that never answers is said in words, and the page passes the gate at every width.
const syncthingDetail: Pick<GatedView, 'name' | 'path' | 'as' | 'expect'> = {
    name: 'Connection detail (Syncthing)',
    path: '/admin/connections/syncthing-keller',
    as: 'operator',
    // Beyond the board (README of the designs): who sees the link, the way back, the stored key, asking again.
    expect: expectationOf([connectionEditSyncthing], {
        headings: ['Wer sieht den Link?'],
        controls: [
            'link:Zurück zu Verbindungen',
            'button:Ersetzen',
            'button:Erneut abfragen',
        ],
    }),
};

for (const touch of [true, false]) {
    test.describe(
        touch ? 'Syncthing, phone, touch' : 'Syncthing, tablet and desktop',
        () => {
            test.use({ hasTouch: touch, isMobile: touch });

            test('the Syncthing detail page passes the gate at every width and theme', async ({
                page,
            }) => {
                test.setTimeout(240_000);
                await signInAs(page, 'operator');
                await createSyncthingKeller(page);

                // An instance that never answers is said in words, never in its own.
                await expect(
                    page.getByText('Die Ordner ließen sich nicht lesen'),
                ).toBeVisible({ timeout: 20_000 });
                expect(await page.content()).not.toContain(
                    'e2e-fixture-not-a-secret',
                );

                for (const viewport of gateViewports.filter(
                    (v) => v.touch === touch,
                )) {
                    for (const theme of themes) {
                        await assertUiGate(
                            page,
                            syncthingDetail,
                            viewport,
                            theme,
                        );
                    }
                }

                await page.goto('/admin/connections/syncthing-keller');
                await page
                    .getByRole('button', { name: 'Verbindung entfernen' })
                    .first()
                    .click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', { name: 'Jetzt entfernen' })
                    .click();
                await expect(page).toHaveURL(/\/connections$/);
            });
        },
    );
}

test('a Plex connection on http cannot start the sign-in, and says why', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/admin/connections/new/plex');
    await page.getByRole('textbox', { name: 'Anzeigename' }).fill('Plex E2E');
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill('http://plex.example.invalid:32400');
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await expect(
        page.getByRole('heading', { name: 'Plex E2E', level: 1 }),
    ).toBeVisible();

    await expect(
        page.getByRole('button', { name: 'Bei Plex anmelden' }),
    ).toBeDisabled();
    await expect(page.getByText('braucht eine https-Adresse')).toBeVisible();
    // Pasting a token stays possible.
    await expect(page.getByLabel('Plex-Token')).toBeVisible();

    await page
        .getByRole('button', { name: 'Verbindung entfernen' })
        .first()
        .click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Jetzt entfernen' })
        .click();
    await expect(page).toHaveURL(/\/connections$/);
});
