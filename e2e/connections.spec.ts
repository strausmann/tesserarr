// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Page } from '@playwright/test';
import { expect, test } from './support/test';
import {
    assertArtboard,
    createSonarrHd,
    createSyncthingKeller,
} from './support/artboard';
import { detailGate, detailViewsFor } from './support/detail-views';
import { assertUiGate, signInAs } from './support/gate';
import { gateViewports, themes } from './support/views';

// The connections (task 19, Connection-Edit*.dc.html): create one through the form, open its detail page, test
// it (the address never answers: the state says so in words and not what the system said), keep the key out of
// the page, remove it after asking. The detail page passes the gate at every width, with the keyboard open
// on a short phone (field, list and main button stay in reach), in both themes. What the artboards expect of the
// page, and how it gets into their states, is in e2e/support/detail-views.ts.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

const SONARR = '/admin/connections/sonarr-hd';
const SYNCTHING = '/admin/connections/syncthing-keller';

/** Every state of every artboard of this page at this kind of width. */
async function walkStates(
    page: Page,
    path: string,
    width: 'desktop' | 'phone',
): Promise<void> {
    for (const view of detailViewsFor(path, width)) {
        for (const state of view.expect.states) {
            const enter = view.states[state];
            expect(
                enter,
                `view "${view.name}" knows how to get into "${state}"`,
            ).toBeDefined();
            await page.goto(view.path);
            await enter!(page);
            await assertArtboard(page, view.expect);
        }
    }
}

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
    const width = touch ? 'phone' : 'desktop';

    test.describe(touch ? 'phone, touch' : 'tablet and desktop', () => {
        test.use({ hasTouch: touch, isMobile: touch });

        test('the detail page passes the gate at every width and theme', async ({
            page,
        }) => {
            // Up to ten runs of the gate (five viewports, two themes) in one test.
            test.setTimeout(180_000);
            await signInAs(page, 'operator');
            await createSonarrHd(page);

            for (const viewport of gateViewports.filter(
                (v) => v.touch === touch,
            )) {
                for (const theme of themes) {
                    await assertUiGate(
                        page,
                        detailGate(SONARR, width),
                        viewport,
                        theme,
                    );
                }
            }
            await walkStates(page, SONARR, width);

            await page.goto(SONARR);
            if (touch) {
                // "Ersetzen" opens the field the phone board draws.
                await page.getByRole('button', { name: 'Ersetzen' }).click();
                await expect(page.getByLabel('API-Schlüssel')).toHaveAttribute(
                    'type',
                    'password',
                );
            }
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
for (const touch of [true, false]) {
    const width = touch ? 'phone' : 'desktop';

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
                await walkStates(page, SYNCTHING, width);
                expect(await page.content()).not.toContain(
                    'e2e-fixture-not-a-secret',
                );

                for (const viewport of gateViewports.filter(
                    (v) => v.touch === touch,
                )) {
                    for (const theme of themes) {
                        await assertUiGate(
                            page,
                            detailGate(SYNCTHING, width),
                            viewport,
                            theme,
                        );
                    }
                }

                await page.goto(SYNCTHING);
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
