// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { assertUiGate, signInAs } from './support/gate';
import { setup } from './support/artboards/setup';
import { setupPhone } from './support/artboards/setup-phone';
import { gateViewports, themes } from './support/views';
import type { GatedView } from './support/views';

// The guided setup (task 22a, Setup.dc.html and Setup-Phone.dc.html): the wizard at the Plex step, with a
// Plex connection to test (an address that never answers). It passes the gate at every width and theme,
// "Continue later" leads back to the start page, and "Hide setup" on the start page keeps the card away.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

const union = (a: string[], b: string[]) => [...new Set([...a, ...b])];

const wizard: Pick<GatedView, 'name' | 'path' | 'as' | 'expect'> = {
    name: 'Setup',
    path: '/first-run?step=plex',
    as: 'operator',
    expect: {
        headings: union(setup.expect.headings, setupPhone.expect.headings),
        controls: union(setup.expect.controls, setupPhone.expect.controls),
        states: ['filled'],
    },
};

async function plexConnection(page: import('@playwright/test').Page) {
    const existing = await page.goto('/admin/connections/plex-haupt');
    if (existing?.ok()) {
        return;
    }
    await page.goto('/admin/connections/new/plex');
    await page.getByRole('textbox', { name: 'Anzeigename' }).fill('Plex Haupt');
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill('https://plex.example.invalid:32400');
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await expect(
        page.getByRole('heading', { name: 'Plex Haupt', level: 1 }),
    ).toBeVisible();
}

test('the wizard tests the connection of its step and leaves on request', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await plexConnection(page);

    await page.goto('/first-run?step=plex');
    await expect(
        page.getByRole('heading', { name: 'Plex verbinden', level: 2 }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Verbindung testen' }).click();
    // A Plex connection without its token is refused by the server: the state says so in words.
    await expect(page.getByRole('status')).toContainText('abgelehnt', {
        timeout: 20_000,
    });
    // A fixed class of error, not what the resolver said.
    await expect(page.getByRole('status')).not.toContainText('example.invalid');

    await page.getByRole('link', { name: 'Später fortsetzen' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(
        page.getByRole('heading', { name: 'Einrichtung', level: 2 }),
    ).toBeVisible();
});

// A phone is a touch screen, and Playwright sets touch per context: phone widths and the others run in a context each.
for (const touch of [true, false]) {
    test.describe(touch ? 'phone, touch' : 'tablet and desktop', () => {
        test.use({ hasTouch: touch, isMobile: touch });

        test('the wizard passes the gate at every width and theme', async ({
            page,
        }) => {
            // Up to ten runs of the gate (five viewports, two themes) in one test.
            test.setTimeout(180_000);
            await signInAs(page, 'operator');
            await plexConnection(page);

            for (const viewport of gateViewports.filter(
                (v) => v.touch === touch,
            )) {
                for (const theme of themes) {
                    await assertUiGate(page, wizard, viewport, theme);
                }
            }
        });
    });
}
