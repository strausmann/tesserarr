// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Browser, Page } from '@playwright/test';
import { expect, test } from './support/test';
import { signInAs } from './support/gate';

// The operator makes the second factor mandatory while somebody without one
// has a page open: their next write is refused and the page says so, without
// leaving or losing what was typed (lib/door.svelte.ts). The switch is one
// setting of the whole instance, so it is put back afterwards (workers: 1).

test.use({ locale: 'de-DE' });

async function requireForEverybody(
    browser: Browser,
    on: boolean,
): Promise<void> {
    const operator = await browser.newContext({ locale: 'de-DE' });
    try {
        const page: Page = await operator.newPage();
        await signInAs(page, 'operator');
        await page.goto('/settings/sign-in');
        const toggle = page.getByRole('checkbox', {
            name: /Zweiter Faktor für alle Pflicht/,
        });
        if ((await toggle.isChecked()) === on) {
            return;
        }
        await toggle.setChecked(on);
        await page
            .getByRole('button', { name: 'Speichern', exact: true })
            .click();
        await expect(
            page.getByText('Anmelde-Einstellungen gespeichert.'),
        ).toBeVisible();
    } finally {
        await operator.close();
    }
}

test.afterEach(async ({ browser }) => {
    await requireForEverybody(browser, false);
});

test('an open page is told when the second factor becomes mandatory, and what it sent is refused', async ({
    browser,
    page,
}) => {
    await signInAs(page, 'friend');
    await page.goto('/settings/profile');
    const name = page.getByLabel('Anzeigename');
    await name.fill('Typed before the switch');

    await requireForEverybody(browser, true);

    const answer = page.waitForResponse(
        (response) => response.request().method() !== 'GET',
    );
    await page.locator('[data-test="update-profile-button"]').click();
    expect((await answer).status()).toBe(403);
    await expect(
        page.getByRole('dialog', { name: 'Zweiter Faktor nötig' }),
    ).toBeVisible();
    await expect(name).toHaveValue('Typed before the switch');
    expect(new URL(page.url()).pathname).toBe('/settings/profile');
});
