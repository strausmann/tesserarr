// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { createSonarrHd, seedStartPage } from './support/artboard';
import { signInAs } from './support/gate';

// "Alle testen" of the status page (Status.dc.html, task P12): one click starts one queued run that tests every
// service in turn; the page shows that it is running and then the result of each row, without a reload.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test('"Alle testen" tests every service in the background and shows each result', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await signInAs(page, 'operator');
    await page.goto('/status');
    await seedStartPage(page);

    const row = page.getByRole('row', { name: /Sonarr HD/ });
    const button = page.getByRole('button', {
        name: 'Alle testen',
        exact: true,
    });
    await expect(button).toBeEnabled();

    // A mark on the window: a reload would take it away.
    await page.evaluate(() => {
        (window as unknown as { __noReload: boolean }).__noReload = true;
    });
    const answer = page.waitForResponse(
        (r) =>
            r.url().endsWith('/api/v1/app/connections/test-all') &&
            r.request().method() === 'POST',
    );
    await button.click();
    expect((await answer).status()).toBe(202);

    // The run is on the server: the button stays shut until it is done, then the row says when it was tested.
    await expect(row).toContainText('Nicht erreichbar', { timeout: 60_000 });
    await expect(row).not.toContainText('nie');
    await expect(button).toBeEnabled({ timeout: 60_000 });
    expect(
        await page.evaluate(
            () => (window as unknown as { __noReload?: boolean }).__noReload,
        ),
    ).toBe(true);
});

test('a second run is refused while one is on, and the page says so', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await signInAs(page, 'operator');
    await createSonarrHd(page);
    await page.goto('/status');

    const post = () =>
        page.evaluate(async () => {
            const token = decodeURIComponent(
                document.cookie
                    .split('; ')
                    .find((c) => c.startsWith('XSRF-TOKEN='))
                    ?.slice('XSRF-TOKEN='.length) ?? '',
            );
            const r = await fetch('/api/v1/app/connections/test-all', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'tesserarr',
                    'X-XSRF-TOKEN': token,
                    Accept: 'application/json',
                },
            });

            return r.status;
        });

    const [first, second] = await Promise.all([post(), post()]);
    expect([first, second].sort((a, b) => a - b)).toEqual([202, 409]);
    await expect(
        page.getByRole('button', { name: 'Alle testen', exact: true }),
    ).toBeEnabled({ timeout: 60_000 });
});
