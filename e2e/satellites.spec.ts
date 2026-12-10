// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// The satellites page (task 18, Satellites.dc.html): register one, see its
// token once, send a probe job, revoke after asking; a friend is refused.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test('an operator registers a satellite, sees its token once and revokes it', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/satellites');
    await expect(
        page.getByRole('heading', { name: 'Noch keine Satelliten' }),
    ).toBeVisible();

    await page
        .getByRole('button', { name: 'Satellit registrieren', exact: true })
        .click();
    const dialog = page.getByRole('dialog', { name: 'Satellit registrieren' });
    await dialog.getByLabel('Name des Satelliten').fill('E2E Garage');
    // Enter in the only field sends the form, like the button does.
    await dialog.getByLabel('Name des Satelliten').press('Enter');

    // The token once, in a compose file that does not hold it.
    await expect(
        page.getByRole('heading', {
            name: 'Satellit „E2E Garage“ registriert',
        }),
    ).toBeVisible();
    const token = await page.getByLabel('Satelliten-Token').textContent();
    expect(token).toContain('|tsr_');
    await expect(
        page.getByLabel('Docker Compose für den Rechner mit den Medien'),
    ).toContainText('TESSERARR_SATELLITE_TOKEN_FILE');
    await expect(
        page.getByLabel('Docker Compose für den Rechner mit den Medien'),
    ).not.toContainText('tsr_');

    // Never reported yet: the state says so in words.
    const row = page.getByRole('row', { name: /E2E Garage/ });
    await expect(row).toContainText('Wartet auf erste Meldung');

    // A probe job from the row; the answer is in words.
    await page
        .getByRole('button', { name: 'Prüfauftrag an E2E Garage senden' })
        .click();
    await expect(page.getByRole('status')).toContainText(
        'Prüfauftrag an E2E Garage gesendet',
    );

    // Revoking asks first; nothing happens before.
    await page
        .getByRole('button', { name: 'Satellit E2E Garage widerrufen' })
        .click();
    const confirm = page.getByRole('dialog', {
        name: 'Satellit „E2E Garage“ widerrufen?',
    });
    await confirm.getByRole('button', { name: 'Jetzt widerrufen' }).click();
    await expect(row).toContainText('Widerrufen');
    await expect(
        page.getByRole('button', { name: 'Satellit E2E Garage widerrufen' }),
    ).toHaveCount(0);

    // After a reload the token is gone from the page.
    await page.reload();
    await expect(page.getByLabel('Satelliten-Token')).toHaveCount(0);
});

test('a friend is refused', async ({ page }) => {
    await signInAs(page, 'friend');
    const response = await page.goto('/satellites');
    expect(response?.status()).toBe(403);
});
