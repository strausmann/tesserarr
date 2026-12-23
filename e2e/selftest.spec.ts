// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// The self-test (task 23, Status.dc.html): reached from the status page, one row per check with its state as a
// word, asked again with a button. The e2e stack has a database, a worker and Reverb but no scheduler, so the
// scheduler row is the one that fails; the others are not asserted by state (they depend on timing).

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test('an operator opens the self-test from the status page and asks again', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/status');
    await page.getByRole('link', { name: 'Selbsttest' }).click();
    await expect(page).toHaveURL(/\/admin\/selftest$/);

    await expect(
        page.getByRole('heading', { name: 'Selbsttest' }),
    ).toBeVisible();
    await expect(page.locator('tr[data-check]')).toHaveCount(10);
    await expect(
        page.locator('tr[data-check="database"]').getByText('In Ordnung'),
    ).toBeVisible();
    await expect(
        page.locator('tr[data-check="scheduler"]').getByText('Fehlgeschlagen'),
    ).toBeVisible();
    await expect(page.getByRole('status')).toContainText('Fehlgeschlagen');

    // No address, path or key in what the page says.
    const text = await page.locator('main').innerText();
    expect(text).not.toMatch(/\/app\/|127\.0\.0\.1|APP_KEY=/);

    await page.getByRole('button', { name: 'Erneut prüfen' }).click();
    await expect(
        page.getByRole('button', { name: 'Erneut prüfen' }),
    ).toBeEnabled();
    await expect(page.locator('tr[data-check]')).toHaveCount(10);
});

test('the self-test is reachable on a short phone with the keyboard open', async ({
    page,
}) => {
    await page.setViewportSize({ width: 360, height: 420 });
    await signInAs(page, 'operator');
    await page.goto('/admin/selftest');

    const again = page.getByRole('button', { name: 'Erneut prüfen' });
    await again.scrollIntoViewIfNeeded();
    await expect(again).toBeInViewport();
    const box = await again.boundingBox();
    expect(box?.height ?? 0).toBeGreaterThanOrEqual(40);
});
