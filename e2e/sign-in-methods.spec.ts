// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

/*
 * The connected sign-in methods on My account (task 16): the section is
 * there, names the ways in the account has, and stays usable on a short
 * viewport (a phone with its keyboard open).
 */

test.use({ locale: 'de-DE' });

test('lists the sign-in methods of the account', async ({ page }) => {
    await signInAs(page, 'operator');
    await page.goto('/account');

    const section = page.getByRole('region', {
        name: 'Verbundene Anmeldewege',
    });
    await expect(section).toBeVisible();
    await expect(
        section.getByRole('heading', { name: 'Weiteren Anmeldeweg verbinden' }),
    ).toBeVisible();
});

test('keeps the section reachable on a short viewport', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 360 });
    await signInAs(page, 'operator');
    await page.goto('/account');

    const heading = page.getByRole('heading', {
        name: 'Verbundene Anmeldewege',
    });
    await heading.scrollIntoViewIfNeeded();
    await expect(heading).toBeInViewport();
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth >
            document.documentElement.clientWidth,
    );
    expect(overflow).toBe(false);
});
