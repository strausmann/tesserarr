// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// Header sign-in (task 15, Settings-Auth.dc.html and Login.dc.html): an
// operator switches the method on in the sign-in settings, the sign-in page
// shows its button next to the other ways, and switched off the button is
// gone again. The e2e instance has the shared secret set (scripts/e2e/run.sh);
// the entry itself is tried through the test portal in header-auth.spec.ts.

test.use({ locale: 'de-DE' });

test('an operator switches the header sign-in on, the sign-in page shows its button until it is switched off', async ({
    browser,
}) => {
    const operator = await browser.newContext({ locale: 'de-DE' });
    const page = await operator.newPage();
    await signInAs(page, 'operator');
    await page.goto('/settings/sign-in');

    await expect(
        page.getByRole('heading', { name: /Kopfzeilen-Anmeldung/ }),
    ).toBeVisible();

    const guest = await browser.newContext({ locale: 'de-DE' });
    const login = await guest.newPage();
    await login.goto('/login');
    await expect(
        login.getByRole('link', { name: 'Mit deiner Portal-Anmeldung weiter' }),
    ).toHaveCount(0);

    await page
        .getByRole('switch', { name: /Anmeldung hinter einem Proxy erlauben/ })
        .check();
    await page
        .getByRole('button', { name: 'Kopfzeilen-Anmeldung speichern' })
        .click();
    await expect(
        page.getByText('Kopfzeilen-Anmeldung gespeichert.'),
    ).toBeVisible();

    await login.reload();
    await expect(
        login.getByRole('link', { name: 'Mit deiner Portal-Anmeldung weiter' }),
    ).toBeVisible();

    await page
        .getByRole('switch', { name: /Anmeldung hinter einem Proxy erlauben/ })
        .uncheck();
    const saved = page.waitForResponse(
        (response) =>
            response.url().endsWith('/settings/sign-in/header') &&
            response.request().method() === 'PUT',
    );
    await page
        .getByRole('button', { name: 'Kopfzeilen-Anmeldung speichern' })
        .click();
    await saved;
    await login.reload();
    await expect(
        login.getByRole('link', { name: 'Mit deiner Portal-Anmeldung weiter' }),
    ).toHaveCount(0);

    await guest.close();
    await operator.close();
});
