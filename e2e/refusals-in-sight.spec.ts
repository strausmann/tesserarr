// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';

// A refusal on the account page is where the person is looking: the page keeps its place, and the message is inside
// the visible part of the page or of the dialog that asked. The short window is a phone with its on-screen keyboard
// open.

test.use({ locale: 'de-DE' });

for (const viewport of [
    { width: 1280, height: 900 },
    { width: 360, height: 780 },
    { width: 360, height: 360 },
]) {
    const at = `at ${viewport.width}×${viewport.height}`;

    test(`a refused connect keeps the page in place and is in sight ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/full');
        // Plex is offered by the page and switched off at the server, which therefore refuses for real. Switching it
        // on for the whole instance would show it to every other spec. The document is changed in the browser: one
        // answered by the test would be kept from loading its own scripts.
        const offered =
            '"targets":[{"method":"plex","provider":null,"name":null}]';
        await page.addInitScript((targets) => {
            new MutationObserver((_, observer) => {
                const data = document.querySelector('script[data-page="app"]');
                // The element after the data is there: the data is parsed to its end.
                if (data && document.getElementById('app')) {
                    data.textContent = data.textContent!.replace(
                        '"targets":[]',
                        targets,
                    );
                    observer.disconnect();
                }
            }).observe(document, { childList: true, subtree: true });
        }, offered);
        await page.route('**/account/identities/link', async (route) => {
            // The refusal sends the browser back to the account page; that answer offers Plex again.
            const response = await route.fetch();
            const body = (await response.text()).replace(
                '"targets":[]',
                offered,
            );
            await route.fulfill({ response, body });
        });
        await page.goto('/account');

        const connect = page.getByRole('button', {
            name: 'Mit Plex verbinden',
        });
        await connect.evaluate((element) =>
            element.scrollIntoView({ block: 'end' }),
        );
        const before = await page.evaluate(() => window.scrollY);
        expect(before).toBeGreaterThan(0);
        const answered = page.waitForResponse('**/account/identities/link');
        await connect.click();
        await answered;

        const refusal = page.getByRole('alert');
        await expect(refusal).toHaveCount(1);
        await expect(refusal).toBeInViewport({ ratio: 1 });
        expect(
            await page.evaluate(() => window.scrollY),
        ).toBeGreaterThanOrEqual(before);
    });

    test(`a refused removal of a passkey is said once, in sight in its dialog, ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/sole');
        await page.goto('/account');
        await page
            .getByRole('button', { name: 'Passkey E2E Only Key ändern' })
            .click();
        const dialog = page.getByRole('dialog');

        await dialog.getByRole('button', { name: 'Passkey entfernen' }).click();

        const refusal = dialog.getByRole('alert');
        await expect(refusal).toBeInViewport({ ratio: 1 });
        // Also behind the dialog, where assistive technology is not offered it.
        await expect(page.locator('[role="alert"]')).toHaveCount(1);
    });

    test(`a refused name of a passkey is in sight in its dialog ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/sole');
        await page.goto('/account');
        await page
            .getByRole('button', { name: 'Passkey E2E Only Key ändern' })
            .click();
        const dialog = page.getByRole('dialog');

        // Longer than the server takes; the field itself does not stop it.
        await dialog.getByLabel('Gerätename').fill('x'.repeat(101));
        // Scrolled down to the button, as on a screen the keyboard has made short.
        const save = dialog.getByRole('button', { name: 'Name speichern' });
        await save.evaluate((element) =>
            element.scrollIntoView({ block: 'start' }),
        );
        await save.click();

        const refusal = dialog.getByRole('alert');
        await expect(refusal).toHaveCount(1);
        await expect(refusal).toBeInViewport({ ratio: 1 });
    });

    test(`a key removal whose confirmation was used up meanwhile is said in sight ${at}`, async ({
        page,
        context,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/sole');
        await page.goto('/account');
        const other = await context.newPage();
        await other.goto('/account');
        let usedUp = 0;
        // Between the question and the request: the server says the confirmation is there, then a second tab
        // spends it. Letting go of held mail needs the same one and changes nothing where none is held.
        await page.route('**/confirmation/pgp_key', async (route) => {
            const answer = await route.fetch();
            expect(await answer.json()).toMatchObject({ confirmed: true });
            usedUp = await other.evaluate(async () => {
                const token = /XSRF-TOKEN=([^;]+)/.exec(document.cookie)![1]!;
                const response = await fetch('/account/pgp-key/hold', {
                    method: 'DELETE',
                    headers: {
                        'X-XSRF-TOKEN': decodeURIComponent(token),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    redirect: 'manual',
                });

                return response.type === 'opaqueredirect' ? 1 : response.status;
            });
            await route.fulfill({ response: answer });
        });

        const remove = page.getByRole('button', {
            name: 'Schlüssel entfernen',
            exact: true,
        });
        await remove.click();
        const confirm = page.getByRole('button', {
            name: 'Entfernen, unverschlüsselt senden',
        });
        await confirm.evaluate((element) =>
            element.scrollIntoView({ block: 'end' }),
        );
        await confirm.click();

        const refusal = page.getByRole('alert');
        await expect(refusal).toHaveCount(1);
        // Not 1: a fraction of a pixel stays behind the edge where the page scrolls by whole pixels.
        await expect(refusal).toBeInViewport({ ratio: 0.99 });
        expect(usedUp).toBe(1);
        // Nothing was removed.
        await expect(remove).toBeFocused();
    });

    test(`a token without a permission keeps the field and its message in sight ${at}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.goto('/_testing/login/operator');
        await page.goto('/tokens');
        const form = page.locator('form', {
            has: page.locator('#tk-permissions'),
        });
        await form.locator('input[name="name"]').fill('no permission');
        for (const box of await form.getByRole('checkbox').all()) {
            await box.uncheck();
        }

        await form.getByRole('button', { name: 'Token erzeugen' }).click();

        const box = form.getByRole('checkbox').first();
        await expect(box).toBeFocused();
        await expect(page.locator('#tk-perm-error')).toBeInViewport({
            ratio: 1,
        });
        // In sight, and not behind the bar a narrow window has at its top.
        await expect(box).toBeInViewport({ ratio: 1 });
        expect(
            await box.evaluate(
                (element) =>
                    element.getBoundingClientRect().top -
                    (document
                        .querySelector('.tr-topbar')
                        ?.getBoundingClientRect().bottom ?? 0),
            ),
        ).toBeGreaterThanOrEqual(0);
    });
}
