// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// Plex sign-in (task 14, Settings-Auth.dc.html and Login.dc.html): an
// operator switches Plex on in the sign-in settings, the sign-in page shows
// "Mit Plex anmelden" next to the other ways, and switched off the button is
// gone again. plex.tv is never contacted: the button is looked at, not
// pressed (pressing it starts a PIN at the real plex.tv).

test.use({ locale: 'de-DE' });

test('an operator switches Plex on, the sign-in page shows its button until it is switched off', async ({
    browser,
}) => {
    const operator = await browser.newContext({ locale: 'de-DE' });
    const page = await operator.newPage();
    await signInAs(page, 'operator');
    await page.goto('/settings/sign-in');

    await expect(page.getByRole('heading', { name: 'Plex' })).toBeVisible();
    // Only the two settings Plex has: it sends nothing to prove a factor with.
    // (Scoped to its form: the header sign-in below it has two of its own.)
    const plexForm = page.getByRole('form', { name: 'Plex' });
    await expect(plexForm.getByRole('radio')).toHaveCount(2);
    await expect(
        plexForm.getByRole('radio', { name: /Den eigenen zweiten Faktor/ }),
    ).toBeChecked();

    const guest = await browser.newContext({ locale: 'de-DE' });
    const login = await guest.newPage();
    await login.goto('/login');
    await expect(
        login.getByRole('button', { name: 'Mit Plex anmelden' }),
    ).toHaveCount(0);

    await page
        .getByRole('switch', { name: /Anmeldung mit Plex erlauben/ })
        .check();
    await page.getByRole('button', { name: 'Plex speichern' }).click();
    await expect(page.getByText('Plex-Anmeldung gespeichert.')).toBeVisible();

    await login.reload();
    await expect(
        login.getByRole('button', { name: 'Mit Plex anmelden' }),
    ).toBeVisible();

    // Switching it off needs no new proof.
    await page
        .getByRole('switch', { name: /Anmeldung mit Plex erlauben/ })
        .uncheck();
    const saved = page.waitForResponse(
        (response) =>
            response.url().endsWith('/settings/sign-in/plex') &&
            response.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Plex speichern' }).click();
    await saved;
    await login.reload();
    await expect(
        login.getByRole('button', { name: 'Mit Plex anmelden' }),
    ).toHaveCount(0);

    await guest.close();
    await operator.close();
});
