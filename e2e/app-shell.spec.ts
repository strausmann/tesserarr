// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import type { Page } from '@playwright/test';
import { assertArtboard } from './support/artboard';
import { menuPhone } from './support/artboards/menu-phone';
import { serveFixtures } from './support/fixtures';
import { assertFrameStops, FRAME_STOPS, signInAs } from './support/gate';

// The app frame (layouts/app/AppSidebarLayout.svelte): a fixed sidebar from
// 1024 px, below a top bar with the menu button and the whole navigation in
// a drawer. Checked once here, not per view (e2e/support/artboards/spec.ts).
// German, the language of the canvas.

test.use({ locale: 'de-DE' });

const narrow = { width: 360, height: 800 };
const wide = { width: 1440, height: 900 };
const phone = { width: 390, height: 844 };

const menuButton = (page: Page) =>
    page.getByRole('button', { name: 'Menü öffnen' });
const drawer = (page: Page) => page.getByRole('dialog', { name: 'Navigation' });

async function openAt(page: Page, size: { width: number; height: number }) {
    await page.setViewportSize(size);
    await signInAs(page, 'operator');
    await page.goto('/dashboard');
}

test.describe('app frame, narrow', () => {
    test.beforeEach(async ({ page }) => openAt(page, narrow));

    test('hides the sidebar and shows the hamburger at narrow width', async ({
        page,
    }) => {
        await expect(menuButton(page)).toBeVisible();
        await expect(
            page.getByRole('complementary', { name: 'Navigation' }),
        ).toBeHidden();
        await expect(
            page.getByRole('navigation', { name: 'Hauptnavigation' }),
        ).toHaveCount(0);
    });

    test('keeps 12 px above the content of the top bar (issue #15), more under a notch', async ({
        page,
    }) => {
        const padding = await page
            .locator('.tr-topbar')
            .evaluate((bar) => parseFloat(getComputedStyle(bar).paddingTop));

        // No notch in the test browser: the safe area is 0 and the 12 px of the issue stay.
        expect(padding).toBeGreaterThanOrEqual(12);
    });

    test('opens and closes the drawer with the hamburger and keeps aria-expanded in sync', async ({
        page,
    }) => {
        await expect(menuButton(page)).toHaveAttribute(
            'aria-expanded',
            'false',
        );
        await expect(menuButton(page)).toHaveAttribute(
            'aria-controls',
            'tr-nav-drawer',
        );
        await menuButton(page).click();
        await expect(drawer(page)).toBeVisible();
        await expect(drawer(page)).toHaveAttribute('id', 'tr-nav-drawer');
        await expect(menuButton(page)).toHaveAttribute('aria-expanded', 'true');

        await drawer(page)
            .getByRole('button', { name: 'Menü schließen' })
            .click();
        await expect(drawer(page)).toHaveCount(0);
        await expect(menuButton(page)).toHaveAttribute(
            'aria-expanded',
            'false',
        );
    });

    test('keeps focus inside the open drawer and returns it to the hamburger on close', async ({
        page,
    }) => {
        await menuButton(page).click();
        await expect(drawer(page)).toBeVisible();
        const inDrawer = () =>
            page.evaluate(() =>
                Boolean(
                    document
                        .getElementById('tr-nav-drawer')
                        ?.contains(document.activeElement),
                ),
            );
        expect(await inDrawer(), 'the focus moves into the drawer').toBe(true);

        // More stops than the drawer has, forwards and backwards.
        const stops = await drawer(page).locator('a[href], button').count();
        for (let i = 0; i < stops + 3; i++) {
            await page.keyboard.press('Tab');
            expect(await inDrawer(), `Tab ${i + 1} stays in the drawer`).toBe(
                true,
            );
        }
        for (let i = 0; i < stops + 3; i++) {
            await page.keyboard.press('Shift+Tab');
            expect(
                await inDrawer(),
                `Shift+Tab ${i + 1} stays in the drawer`,
            ).toBe(true);
        }

        await drawer(page)
            .getByRole('button', { name: 'Menü schließen' })
            .click();
        await expect(menuButton(page)).toBeFocused();
    });

    test('closes the drawer with Escape', async ({ page }) => {
        await menuButton(page).click();
        await expect(drawer(page)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(drawer(page)).toHaveCount(0);
        await expect(menuButton(page)).toBeFocused();
    });

    test('closes the drawer with a tap beside it', async ({ page }) => {
        await menuButton(page).click();
        await expect(drawer(page)).toBeVisible();
        await page.mouse.click(narrow.width - 10, narrow.height / 2);
        await expect(drawer(page)).toHaveCount(0);
        await expect(menuButton(page)).toBeFocused();
    });

    test('shows account, sign-out and the version in the drawer', async ({
        page,
    }) => {
        await menuButton(page).click();
        const open = drawer(page);
        await expect(
            open.getByRole('link', { name: /E2E Operator.*Mein Konto/ }),
        ).toBeVisible();
        await expect(
            open.getByRole('button', { name: 'Abmelden' }),
        ).toBeVisible();
        await expect(
            open.getByRole('button', {
                name: /^Tesserarr \S+ · Über und Lizenzen$/,
            }),
        ).toBeVisible();
    });

    // The update notice in the drawer needs a second version:
    // e2e/update-notice.spec.ts ("shows account, sign-out, version and the
    // update notice in the drawer").

    test('closes the drawer when a link is followed', async ({ page }) => {
        await menuButton(page).click();
        await drawer(page)
            .getByRole('link', { name: /Mein Konto/ })
            .click();
        await expect(page).toHaveURL(/\/account$/);
        await expect(drawer(page)).toHaveCount(0);
    });
});

// Menu-Phone.dc.html, at its size and with touch.
test.describe('app frame, phone', () => {
    test.use({ viewport: phone, hasTouch: true, isMobile: true });
    test.beforeEach(async ({ page }) => openAt(page, phone));

    test('shows the open menu of its artboard', async ({ page }) => {
        await menuButton(page).tap();
        await expect(drawer(page)).toBeVisible();
        // Sign-out is a button, not a link as in the canvas: it posts.
        await assertArtboard(page, {
            ...menuPhone.expect,
            controls: menuPhone.expect.controls.map((c) =>
                c === 'link:Abmelden' ? 'button:Abmelden' : c,
            ),
        });
    });
});

test.describe('app frame, wide', () => {
    test.beforeEach(async ({ page }) => openAt(page, wide));

    test('shows the fixed sidebar and no hamburger at wide width', async ({
        page,
    }) => {
        await expect(menuButton(page)).toBeHidden();
        const sidebar = page.getByRole('complementary', { name: 'Navigation' });
        await expect(sidebar).toBeVisible();
        await expect(
            sidebar.getByRole('navigation', { name: 'Hauptnavigation' }),
        ).toBeVisible();
        await expect(
            sidebar.getByRole('link', { name: 'Startseite' }),
        ).toHaveAttribute('aria-current', 'page');
        await expect(
            sidebar.getByRole('button', { name: 'Abmelden' }),
        ).toBeVisible();
    });
});

test.describe('language', () => {
    test('follows the browser and then the profile', async ({ page }) => {
        await openAt(page, wide);
        await expect(
            page.getByRole('heading', { name: 'Startseite', level: 1 }),
        ).toBeVisible();
        await expect(page.locator('html')).toHaveAttribute('lang', 'de');

        await page.goto('/settings/appearance');
        await Promise.all([
            page.waitForResponse((r) => r.url().endsWith('/settings/language')),
            page.getByRole('radio', { name: 'English' }).check(),
        ]);
        // The Inertia visit swaps the props; <html lang> follows without a reload.
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await page.goto('/dashboard');
        await expect(
            page.getByRole('heading', { name: 'Home', level: 1 }),
        ).toBeVisible();

        await page.goto('/settings/appearance');
        await Promise.all([
            page.waitForResponse((r) => r.url().endsWith('/settings/language')),
            page.getByRole('radio', { name: 'As the browser says' }).check(),
        ]);
        await page.goto('/dashboard');
        await expect(
            page.getByRole('heading', { name: 'Startseite', level: 1 }),
        ).toBeVisible();
    });
});

// The tab stops of the frame (skip link, top bar, sidebar), checked here once
// instead of in every view of the UI gate: the frame is the same on every
// page (e2e/support/gate.ts, FOCUS_STOPS).
test.describe('app frame, tab stops', () => {
    test('keeps the frame of the operator within its limit at 1440', async ({
        page,
    }) => {
        await openAt(page, wide);
        const stops = await assertFrameStops(page);
        expect(stops, 'the frame has tab stops').toBeGreaterThan(0);
        expect(stops).toBeLessThanOrEqual(FRAME_STOPS);
    });

    test('fails on a frame with one stop more than its limit', async ({
        page,
    }) => {
        await serveFixtures(page);
        await page.setViewportSize(wide);
        await page.goto('/_fixtures/frame-too-many.html');

        await expect(assertFrameStops(page)).rejects.toThrow(
            new RegExp(
                `at most ${FRAME_STOPS} tab stops in the app frame \\(has ${FRAME_STOPS + 1}\\)`,
            ),
        );
    });
});
