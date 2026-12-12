// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { signInAs } from './support/gate';
import {
    expectInSight,
    installVisualViewport,
    keyboardModes,
    openKeyboard,
    prepareKeyboard,
} from './support/keyboard';

// The mail settings have their own entry in the navigation (task 10a, fix
// round 1, the operator's decision): beside the settings, for accounts with
// settings.manage. It leads to the mail page in the sidebar (wide) and in the
// drawer (narrow), and the first field of the page stays usable with the
// on-screen keyboard open.

const entry = /^(Mail & PGP)$/;

/** Scrolls the page so that the element ends just above the keyboard (the visible area), when it lies below it. */
async function scrollAboveKeyboard(what: Locator): Promise<void> {
    await what.evaluate((el) => {
        const view = window.visualViewport!;
        const below =
            el.getBoundingClientRect().bottom -
            (view.offsetTop + view.height) +
            8;
        if (below > 0) {
            window.scrollBy(0, below);
        }
    });
}

/** Opens the mail page through the navigation, as a person would. */
async function openMailThroughNavigation(page: Page): Promise<void> {
    const menu = page.getByRole('button', {
        name: /^(Open menu|Menü öffnen)$/,
    });
    if (await menu.isVisible()) {
        await menu.click();
        await page
            .getByRole('dialog', { name: 'Navigation' })
            .getByRole('link', { name: entry })
            .click();
    } else {
        await page
            .getByRole('complementary', { name: 'Navigation' })
            .getByRole('link', { name: entry })
            .click();
    }
    await expect(page).toHaveURL(/\/settings\/mail$/);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Mail' }),
    ).toBeVisible();
}

for (const size of [
    { width: 1440, height: 900 },
    { width: 390, height: 800 },
]) {
    test(`shows the mail entry to the operator and leads to the mail page, ${size.width}x${size.height}`, async ({
        page,
    }) => {
        await page.setViewportSize(size);
        await signInAs(page, 'operator');
        await page.goto('/dashboard');

        await openMailThroughNavigation(page);
        // The entry marks the page it leads to.
        if (size.width >= 1024) {
            await expect(
                page
                    .getByRole('complementary', { name: 'Navigation' })
                    .getByRole('link', { name: entry }),
            ).toHaveAttribute('aria-current', 'page');
        }
    });
}

test('shows no mail entry to a friend', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await signInAs(page, 'friend');
    await page.goto('/shared');

    await expect(page.getByRole('link', { name: entry })).toHaveCount(0);
});

test.describe('mail page reached by the navigation, on-screen keyboard open', () => {
    test.beforeEach(async ({ context }) => installVisualViewport(context));

    for (const mode of keyboardModes.filter((m) => m.width < 1024)) {
        test(`${mode.name}: the sender address stays in sight and "find server" can be scrolled to`, async ({
            page,
        }) => {
            await signInAs(page, 'operator');
            await page.goto('/dashboard');
            await prepareKeyboard(page, mode);
            await openMailThroughNavigation(page);

            const field = page
                .getByRole('textbox', {
                    name: /^(Sender address|Absenderadresse)/,
                })
                .first();
            await field.focus();
            await page.keyboard.type('tesserarr@example.org');
            await openKeyboard(page, mode);

            // A field on a page (not in a dialog): the browser brings the
            // focused field above the keyboard itself, iOS by panning, which
            // the stand-in of the covered mode does not do; the page has to
            // let it get there.
            await scrollAboveKeyboard(field);
            await expectInSight(field, 'the sender address');
            // The button below the form may sit under the keyboard, but
            // scrolling brings it above it.
            const find = page.getByRole('button', {
                name: /^(Find server|Server suchen)$/,
            });
            await scrollAboveKeyboard(find);
            await expectInSight(find, 'find server, scrolled to');
        });
    }
});
