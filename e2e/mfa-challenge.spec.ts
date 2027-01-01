// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Page } from '@playwright/test';
import { expect, test } from './support/test';

// A refused code has to stay on its field with the message. The page comes back with new props after the refusal,
// and it once set the way of the challenge back to the default, which took field and message away.

test.use({ locale: 'de-DE' });

/** Signed in, with the second factor not yet proved: the application asks for it. */
async function challenged(page: Page, role: 'operator' | 'colleague') {
    await page.goto(`/_testing/login/${role}?unproved=1`);
    await page.waitForURL('**/mfa/challenge');
}

test('a wrong recovery code stays on its field and says so', async ({
    page,
}) => {
    await challenged(page, 'operator');
    await page
        .getByRole('button', { name: 'Wiederherstellungscode verwenden' })
        .click();
    const field = page.getByRole('textbox', {
        name: 'Wiederherstellungscode',
    });
    await field.fill('abcde-fghjk');
    await page.getByRole('button', { name: 'Weiter' }).click();

    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('.tr-field-error')).toBeVisible();
});

test('a wrong code of the app of an account with a passkey stays on its field and says so', async ({
    page,
}) => {
    await challenged(page, 'colleague');
    await page
        .getByRole('button', {
            name: 'Code aus der Authenticator-App verwenden',
        })
        .click();
    const field = page.getByRole('textbox', {
        name: 'Code aus der Authenticator-App',
    });
    await field.fill('000000');
    await page.getByRole('button', { name: 'Weiter' }).click();

    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('.tr-field-error')).toBeVisible();
});
