// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// OIDC providers (task 13, Settings-Auth.dc.html and Login.dc.html): an
// operator adds a provider in the sign-in settings, sees the address to
// register at the provider, and the sign-in page shows its button; switched
// off, the button is gone; removed after a question and a fresh second
// factor. No provider is
// contacted: the issuer is a reserved example address.

test.use({ locale: 'de-DE' });

test('an operator adds a provider, the sign-in page shows its button until it is switched off', async ({
    browser,
}) => {
    const operator = await browser.newContext({ locale: 'de-DE' });
    const page = await operator.newPage();
    await signInAs(page, 'operator');
    await page.goto('/settings/sign-in');

    await expect(
        page.getByRole('heading', { name: 'OIDC-Anbieter' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Anbieter hinzufügen' }).click();
    await page
        .getByRole('textbox', { name: 'Anzeigename auf der Anmeldeseite' })
        .fill('Heim-Anmeldung');
    await page
        .getByRole('textbox', { name: 'Aussteller-Adresse (Issuer)' })
        .fill('https://auth.example.org/application/o/tesserarr/');
    await page.getByRole('textbox', { name: 'Client-ID' }).fill('tesserarr');
    await page.getByLabel('Client-Geheimnis').fill('synthetic-e2e-secret');
    await page.getByRole('button', { name: 'Anbieter speichern' }).click();

    const name = page.getByRole('link', { name: 'Heim-Anmeldung' });
    await expect(name).toBeVisible();
    await expect(page.getByText('Verbundene Konten: 0').first()).toBeVisible();
    await name.click();
    await expect(
        page.getByRole('heading', {
            name: 'Anbieter „Heim-Anmeldung“ bearbeiten',
        }),
    ).toBeVisible();
    await expect(
        page.getByText(/\/auth\/oidc\/heim-anmeldung\/callback$/),
    ).toBeVisible();
    // The secret never comes back to the page.
    expect(await page.content()).not.toContain('synthetic-e2e-secret');

    const guest = await browser.newContext({ locale: 'de-DE' });
    const login = await guest.newPage();
    await login.goto('/login');
    await expect(
        login.getByRole('button', { name: 'Mit Heim-Anmeldung anmelden' }),
    ).toBeVisible();

    await page.getByRole('switch', { name: 'Heim-Anmeldung' }).click();
    await expect(
        page.getByText('Abgeschaltet · erscheint nicht auf der Anmeldeseite'),
    ).toBeVisible();
    await login.reload();
    await expect(
        login.getByRole('button', { name: 'Mit Heim-Anmeldung anmelden' }),
    ).toHaveCount(0);

    // Removing takes every account's way in through the provider: it needs a
    // fresh second factor (task review M6). Saving the provider used up the
    // proof of the e2e sign-in; signing in again gives a fresh one.
    await signInAs(page, 'operator');
    await page.goto('/settings/sign-in');
    await page.getByRole('link', { name: 'Heim-Anmeldung' }).click();
    await page
        .getByRole('button', { name: 'Anbieter Heim-Anmeldung entfernen' })
        .click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await dialog
        .getByRole('button', { name: 'Anbieter Heim-Anmeldung entfernen' })
        .click();
    await expect(
        page.getByRole('link', { name: 'Heim-Anmeldung' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('heading', { name: 'Neuer Anbieter' }),
    ).toBeVisible();

    await guest.close();
    await operator.close();
});
