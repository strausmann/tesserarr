// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// The header sign-in against a test portal (task 15): a proxy that adds the
// shared secret and the identity headers (e2e/header-auth/nginx.conf, started
// by scripts/e2e/run.sh). What the browser sees:
//   - through the portal the entry is honoured: the subject is known to
//     nobody, so the sign-in page answers "no account", not a fault;
//   - straight at the instance the same entry is refused, whatever headers
//     the client puts on it: only the portal's address may speak for it.
// Switching the method on needs an operator (the settings spec does the same
// through the page); here the operator's session does it once.

test.use({ locale: 'de-DE' });

const portal = process.env.E2E_HEADER_URL ?? '';
const rawPortal = process.env.E2E_HEADER_RAW_URL ?? '';

test.skip(portal === '', 'no test portal (E2E_HEADER_URL is not set)');

test('the entry is honoured through the portal and refused straight at the instance', async ({
    browser,
}) => {
    const operator = await browser.newContext({ locale: 'de-DE' });
    const settings = await operator.newPage();
    await signInAs(settings, 'operator');
    await settings.goto('/settings/sign-in');
    await settings
        .getByRole('switch', { name: /Anmeldung hinter einem Proxy erlauben/ })
        .check();
    await settings
        .getByRole('button', { name: 'Kopfzeilen-Anmeldung speichern' })
        .click();
    await expect(
        settings.getByText('Kopfzeilen-Anmeldung gespeichert.'),
    ).toBeVisible();

    // Through the portal: the secret and the headers arrive, the subject has no account.
    const viaPortal = await browser.newContext({ locale: 'de-DE' });
    const page = await viaPortal.newPage();
    await page.goto(`${portal}/auth/header`);
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toContainText(
        'Für diese Portal-Anmeldung gibt es noch kein Konto',
    );

    // Straight at the instance, with every header a client could invent.
    const direct = await browser.newContext({
        locale: 'de-DE',
        extraHTTPHeaders: {
            'X-Tesserarr-Header-Auth': 'not-the-secret',
            'Remote-User-Id': 'portal-user-e2e',
            'X-Forwarded-For': '192.0.2.1',
        },
    });
    const refused = await direct.newPage();
    await refused.goto('/auth/header');
    await expect(refused).toHaveURL(/\/login$/);
    await expect(refused.getByRole('alert')).toContainText(
        'Die Anmeldung über dein Portal hat nicht geklappt',
    );

    // A portal that lets underscore and dot spellings through (e2e/header-auth/nginx.conf, :8082) and sets
    // no identity header itself: the instance must not take `Remote_User_Id` / `Remote.User.Id` for the
    // subject. Were one taken, the answer would be "no account yet"; a missing subject is the generic refusal.
    if (rawPortal !== '') {
        const forged = await browser.newContext({
            locale: 'de-DE',
            extraHTTPHeaders: {
                Remote_User_Id: 'portal-user-e2e',
                'Remote.User.Id': 'portal-user-e2e',
            },
        });
        const rawPage = await forged.newPage();
        await rawPage.goto(`${rawPortal}/auth/header`);
        await expect(rawPage).toHaveURL(/\/login$/);
        await expect(rawPage.getByRole('alert')).toContainText(
            'Die Anmeldung über dein Portal hat nicht geklappt',
        );
        await expect(rawPage.getByRole('alert')).not.toContainText(
            'noch kein Konto',
        );
        await forged.close();
    }

    // Switched off again: the other specs expect the sign-in page as it is.
    await settings
        .getByRole('switch', { name: /Anmeldung hinter einem Proxy erlauben/ })
        .uncheck();
    const saved = settings.waitForResponse(
        (response) =>
            response.url().endsWith('/settings/sign-in/header') &&
            response.request().method() === 'PUT',
    );
    await settings
        .getByRole('button', { name: 'Kopfzeilen-Anmeldung speichern' })
        .click();
    expect((await saved).status(), 'switching the method off').toBeLessThan(
        400,
    );

    await direct.close();
    await viaPortal.close();
    await operator.close();
});
