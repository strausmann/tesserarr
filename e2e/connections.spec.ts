// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import { createSonarrHd } from './support/artboard';
import { assertUiGate, signInAs } from './support/gate';
import { gateViewports, themes } from './support/views';
import type { GatedView } from './support/views';

// The connections (task 19, Connection-Edit.dc.html): create one through the form, open its detail page, test
// it (the address never answers: the state says so in words and not what the system said), keep the key out of
// the page, remove it after asking. The detail page passes the gate at every width, with the keyboard open
// on a short phone (field, list and main button stay in reach), in both themes.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

const detail: Pick<GatedView, 'name' | 'path' | 'as' | 'expect'> = {
    name: 'Connection detail',
    path: '/admin/connections/sonarr-hd',
    as: 'operator',
    expect: {
        headings: [
            'Sonarr HD',
            'Wer sieht den Link?',
            'Verbindungstest',
            'Gefahrenbereich',
        ],
        controls: [
            'link:Zurück zu Verbindungen',
            'textbox:Anzeigename',
            'textbox:Kürzel',
            'textbox:Adresse',
            'button:Ersetzen',
            'button:Speichern',
            'link:Abbrechen',
            'button:Verbindung testen',
            'button:Verbindung entfernen',
        ],
        states: [],
    },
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

            for (const viewport of gateViewports.filter(
                (v) => v.touch === touch,
            )) {
                for (const theme of themes) {
                    await assertUiGate(page, detail, viewport, theme);
                }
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
