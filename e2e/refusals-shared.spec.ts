// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';

// What the shared place (resources/js/lib/refusals.ts) does with a refusal, once per kind: a page, a dialog, an action
// without a form, a confirmation that is missing. The server refuses for real.

test.use({ locale: 'de-DE' });

for (const viewport of [
    { width: 1280, height: 900 },
    { width: 360, height: 780 },
    { width: 360, height: 360 },
]) {
    const at = `at ${viewport.width}×${viewport.height}`;

    test(`a refused sign-in focuses its field, which carries the message ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/login');

        const login = page.locator('input[name="login"]');
        // On a phone the form is folded behind a button.
        const unfold = page.getByRole('button', {
            name: 'Mit Benutzername anmelden',
        });
        if (viewport.width < 640) {
            await unfold.click();
        }
        await login.fill('nobody');
        await page.locator('input[name="password"]').fill('not the password');
        const answered = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                response.url().endsWith('/login'),
        );
        await page.locator('[data-test="login-button"]').click();
        await answered;

        await expect(login).toHaveAttribute('aria-invalid', 'true');
        await expect(login).toBeFocused();
        await expect(login).toBeInViewport({ ratio: 1 });
        const described = await login.getAttribute('aria-describedby');
        const message = page.locator(`#${described!.split(' ').at(-1)}`);
        await expect(message).not.toBeEmpty();
        await expect(message).toBeInViewport({ ratio: 1 });
        // The field says it: the shared place adds nothing.
        await expect(page.locator('.tr-refusals[data-open]')).toHaveCount(0);
        await expect(
            page.locator('.tr-refusals .sr-only').filter({ hasText: /\S/ }),
        ).toHaveCount(0);
    });

    test(`a refused role name focuses the field of its dialog ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/operator');
        await page.goto('/roles');
        await page.getByRole('button', { name: 'Rolle anlegen' }).click();
        const dialog = page.getByRole('dialog');
        const name = dialog.locator('input');
        // A name that is taken; the button in the footer is not part of the form.
        await name.fill('operator');
        await dialog.getByRole('button', { name: 'Rolle anlegen' }).click();

        await expect(name).toHaveAttribute('aria-invalid', 'true');
        await expect(name).toBeFocused();
        await expect(name).toBeInViewport({ ratio: 1 });
        const described = await name.getAttribute('aria-describedby');
        const message = dialog.locator(`#${described!.split(' ').at(-1)}`);
        await expect(message).toBeInViewport({ ratio: 1 });
        await expect(page.locator('.tr-refusals[data-open]')).toHaveCount(0);
    });

    test(`Enter and then a click send once, and the refusal stays ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/operator');
        await page.goto('/roles');
        let posts = 0;
        await page.route('**/roles', async (route) => {
            if (route.request().method() === 'POST') {
                posts++;
                // Slow enough for the click to arrive while the first visit runs.
                await new Promise((resolve) => setTimeout(resolve, 900));
            }
            await route.continue();
        });
        await page.getByRole('button', { name: 'Rolle anlegen' }).click();
        const dialog = page.getByRole('dialog');
        const name = dialog.locator('input');
        await name.fill('operator');
        await name.press('Enter');
        await page.waitForTimeout(300);
        await dialog.getByRole('button', { name: 'Rolle anlegen' }).click();

        await expect(name).toHaveAttribute('aria-invalid', 'true');
        // Both visits would have ended by now.
        await page.waitForTimeout(1500);
        await expect(dialog).toBeVisible();
        await expect(name).toHaveAttribute('aria-invalid', 'true');
        expect(posts).toBe(1);
    });

    // The two cases below tell the browser the confirmation is there; the server has none and refuses. Neither page
    // shows that message itself.
    const required =
        'Bestätige diese Änderung zuerst mit einem Passkey oder einem Code aus der Authenticator-App.';

    test(`a form refused for want of a confirmation says so in the shared place ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/friend');
        await page.route('**/confirmation/change_password', (route) =>
            route.fulfill({ json: { confirmed: true, kinds: [] } }),
        );
        await page.goto('/settings/security');
        await page.locator('#current_password').fill('whatever it is');
        await page.locator('#password').fill('a new password of some length');
        await page
            .locator('#password_confirmation')
            .fill('a new password of some length');

        await page.locator('[data-test="update-password-button"]').click();

        const place = page.locator('.tr-refusals[data-open]');
        await expect(place.getByRole('alert')).toHaveText(required);
        await expect(place).toBeInViewport({ ratio: 1 });
        await expect(page.getByText(required)).toHaveCount(1);
        await place.getByRole('button', { name: 'Meldung schließen' }).click();
        await expect(page.getByText(required)).toHaveCount(0);
    });

    test(`a refused button without a form says so in the shared place ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/operator');
        await page.route('**/confirmation/mail_settings', (route) =>
            route.fulfill({ json: { confirmed: true, kinds: [] } }),
        );
        await page.goto('/settings/mail');
        const section = page.locator('section[aria-labelledby="h-policy"]');
        await section.getByRole('checkbox').check();
        const save = section.getByRole('button', { name: 'Speichern' });

        await save.click();

        const place = page.locator('.tr-refusals[data-open]');
        await expect(place.getByRole('alert')).toHaveText(required);
        await expect(place).toBeInViewport({ ratio: 1 });
        await expect(page.getByText(required)).toHaveCount(1);
        // No field was refused: the focus was not taken anywhere.
        await expect(page.locator('[aria-invalid="true"]')).toHaveCount(0);
        expect(
            await page.evaluate(() => document.activeElement?.tagName),
        ).not.toBe('INPUT');
    });
}
