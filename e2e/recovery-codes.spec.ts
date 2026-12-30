// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import { signInAs } from './support/gate';

/*
 * New recovery codes are shown once (Spec 9.3), also for the browser
 * (task 12, review round 1, I2): Inertia keeps the props of every page in
 * the history and shows them again on Back without asking the server. The
 * page fetches the codes once into its own state instead; Back, a reload or
 * Back after signing out show the count only.
 */

const codePattern = /^[a-z2-9]{5}-[a-z2-9]{5}$/;

test.use({ locale: 'de-DE' });

test('shows new recovery codes once, not again on Back, not after signing out', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/account');

    // The e2e operator holds a fresh proof for this change (App\Testing\E2eLoginController).
    await page.getByRole('button', { name: 'Neue Codes erzeugen' }).click();
    await page.waitForURL('**/account/recovery-codes');
    const list = page.getByRole('list', {
        name: 'Deine neuen Wiederherstellungscodes',
    });
    await expect(list.locator('code')).toHaveCount(10);
    const first = (await list.locator('code').first().textContent()) ?? '';
    expect(first).toMatch(codePattern);

    // Not in the page history: Back from the account page shows the count only.
    await page.getByRole('link', { name: 'Zurück zu Mein Konto' }).click();
    await page.waitForURL('**/account');
    await page.goBack();
    await page.waitForURL('**/account/recovery-codes');
    await expect(
        page.getByRole('heading', { name: 'Übrige Codes' }),
    ).toBeVisible();
    await expect(page.getByText(first, { exact: true })).toHaveCount(0);
    expect(
        await page.evaluate(() => JSON.stringify(window.history.state ?? null)),
    ).not.toContain(first);

    // Signed out, Back shows no code either.
    await page.goto('/account');
    await page.evaluate(async () => {
        const token = decodeURIComponent(
            (
                document.cookie
                    .split('; ')
                    .find((c) => c.startsWith('XSRF-TOKEN=')) ?? ''
            ).slice(11),
        );
        await fetch('/logout', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-XSRF-TOKEN': token, Accept: 'text/html' },
        });
    });
    await page.goto('/login');
    await page.goBack();
    // The page Back lands on settles first: a second Back during its load would abort it.
    await page.waitForLoadState('networkidle');
    await page.goBack();
    await expect(page.getByText(first, { exact: true })).toHaveCount(0);
    expect(await page.content()).not.toContain(first);
});
