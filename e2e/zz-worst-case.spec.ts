// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import type { Page } from '@playwright/test';
import { signInAs } from './support/gate';
import { label, labelWith } from './support/lang';
import {
    PHONE_MAX_WIDTH,
    assertLayoutRules,
    assertPhoneRules,
    dialogInsetFindings,
    measurePhone,
} from './support/phone-rules';

// The worst data, on every page and in every dialog (issue #282, review of #290). A page built against one tidy row
// passes the layout rules; these rows are what breaks it: 60 accounts with long, unbroken, empty and non-Latin names, a
// log with the longest actor, tokens, shares with rules and a read index, satellites, open invitations
// (App\Testing\E2eWorstCaseController). Every view is measured in German and English at the widths of a phone (with
// touch) and of a laptop, and in the dark theme on a phone.
//
// The file is named so that it runs last: the data it adds stay in the instance, and a spec that counts rows or
// expects an empty list would otherwise see them. A local run of this file alone seeds the instance first.

// The tests of this file do not depend on one another (the seeding answers the same for a second request): CI cuts the
// suite into shards and lets the shards split this file. Each shard seeds its own instance.
test.describe.configure({ mode: 'parallel' });

type Ids = { user: number; longUser: number; share: number; longShare: number };

type View = { name: string; path: (ids: Ids) => string };

const views: View[] = [
    { name: 'Start page', path: () => '/dashboard' },
    { name: 'Status', path: () => '/status' },
    { name: 'Users', path: () => '/users' },
    { name: 'User, long name', path: (ids) => `/users/${ids.longUser}` },
    { name: 'User, name with a break', path: (ids) => `/users/${ids.user}` },
    { name: 'Roles', path: () => '/roles' },
    { name: 'Audit log', path: () => '/audit' },
    { name: 'Media shares', path: () => '/media-shares' },
    { name: 'New media share', path: () => '/media-shares/new' },
    {
        name: 'Rules of a share',
        path: (ids) => `/media-shares/${ids.share}/grants`,
    },
    {
        name: 'Rules of a share, long name',
        path: (ids) => `/media-shares/${ids.longShare}/grants`,
    },
    { name: 'Satellites', path: () => '/satellites' },
    { name: 'API tokens', path: () => '/tokens' },
    { name: 'Self-test', path: () => '/admin/selftest' },
    { name: 'Sign-in settings', path: () => '/settings/sign-in' },
    { name: 'General settings', path: () => '/settings/general' },
    { name: 'Connections', path: () => '/connections' },
    { name: 'Catalogue', path: () => '/catalog' },
    { name: 'My account', path: () => '/account' },
];

const phones = [
    { name: '360', width: 360, height: 800, theme: 'light' as const },
    { name: '360 dark', width: 360, height: 800, theme: 'dark' as const },
    { name: '390', width: 390, height: 844, theme: 'light' as const },
];
const desktops = [
    { name: '768', width: 768, height: 1024, theme: 'light' as const },
    { name: '900', width: 900, height: 900, theme: 'light' as const },
    { name: '1024', width: 1024, height: 768, theme: 'light' as const },
    { name: '1280', width: 1280, height: 800, theme: 'light' as const },
    { name: '1440', width: 1440, height: 900, theme: 'light' as const },
];

let ids: Ids;

test.beforeAll(async ({ request }) => {
    // Sixty accounts are sixty password hashes; the first request seeds them all.
    test.setTimeout(180_000);
    const answer = await request.get('/_testing/worst-case', {
        timeout: 170_000,
    });
    expect(
        answer.ok(),
        `the worst-case data are seeded (/_testing/worst-case): ${answer.status()} ${(await answer.text()).slice(0, 300)}`,
    ).toBe(true);
    ids = (await answer.json()) as Ids;
});

async function prepare(
    page: Page,
    viewport: { width: number; height: number; theme: 'light' | 'dark' },
): Promise<void> {
    await page.setViewportSize(viewport);
    await page.emulateMedia({ colorScheme: viewport.theme });
    await signInAs(page, 'operator');
}

for (const locale of ['de-DE', 'en-US']) {
    test.describe(`worst-case data, ${locale}`, () => {
        test.use({ locale });

        // English only where the width differs most: a phone and a laptop.
        const only = (name: string) =>
            locale === 'de-DE' || ['360', '1280'].includes(name);

        for (const touch of [true, false]) {
            test.describe(touch ? 'phone, touch' : 'tablet and desktop', () => {
                test.use({ hasTouch: touch, isMobile: touch });

                for (const viewport of touch ? phones : desktops) {
                    if (!only(viewport.name)) {
                        continue;
                    }
                    for (const view of views) {
                        test(`${view.name} at ${viewport.name}`, async ({
                            page,
                        }) => {
                            await prepare(page, viewport);
                            await page.goto(view.path(ids), {
                                waitUntil: 'networkidle',
                            });
                            // A page whose script failed is blank, and a blank page passes every rule.
                            await expect(
                                page.getByRole('heading', { level: 1 }).first(),
                            ).toBeAttached();
                            if (viewport.width <= PHONE_MAX_WIDTH) {
                                await assertPhoneRules(page);
                            } else {
                                await assertLayoutRules(page);
                            }
                        });
                    }
                }
            });
        }
    });
}

// Dialogs: opened on the page that holds them, measured with the same rules and for the space inside their frame.
type Dialog = {
    name: string;
    path: (ids: Ids) => string;
    open: (page: Page) => Promise<void>;
};

const dialogs: Dialog[] = [
    {
        name: 'invite a user',
        path: () => '/users',
        open: async (page) => {
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
        },
    },
    {
        name: 'detail of an open invitation',
        path: () => '/users',
        open: async (page) => {
            // The menu button of the top bar on a phone has the same aria-haspopup: take the one of a row.
            await page
                .locator('.tr-row-open[aria-haspopup="dialog"]')
                .first()
                .click();
        },
    },
    {
        name: 'rename a media share',
        path: () => '/media-shares',
        open: async (page) => {
            await page
                .getByRole('button', {
                    name: labelWith('media_shares.rename', 'name', ''),
                })
                .first()
                .click();
        },
    },
    {
        name: 'register a satellite',
        path: () => '/satellites',
        open: async (page) => {
            await page
                .getByRole('button', { name: label('satellites.register') })
                .first()
                .click();
        },
    },
];

for (const locale of ['de-DE', 'en-US']) {
    test.describe(`dialogs with worst-case data, ${locale}`, () => {
        test.use({ locale });

        for (const touch of [true, false]) {
            test.describe(touch ? 'phone, touch' : 'desktop', () => {
                test.use({ hasTouch: touch, isMobile: touch });
                const sizes = touch ? [phones[0], phones[2]] : [desktops[3]];

                for (const viewport of sizes) {
                    for (const dialog of dialogs) {
                        test(`${dialog.name} at ${viewport.name}`, async ({
                            page,
                        }) => {
                            await prepare(page, viewport);
                            await page.goto(dialog.path(ids), {
                                waitUntil: 'networkidle',
                            });
                            await dialog.open(page);
                            await expect(
                                page.getByRole('dialog'),
                            ).toBeVisible();
                            // The dialog opens with a short scale: measured while it grows, a 44 px button is 43.
                            await page.evaluate(() =>
                                Promise.all(
                                    document
                                        .getAnimations()
                                        .map((a) =>
                                            a.finished.catch(() => null),
                                        ),
                                ),
                            );
                            expect(
                                await dialogInsetFindings(page),
                                'the dialog keeps space inside its frame',
                            ).toEqual([]);
                            if (touch) {
                                await assertPhoneRules(page);
                            } else {
                                await assertLayoutRules(page);
                            }
                        });
                    }
                }
            });
        }
    });
}

// Counter-tests on the real pages: a defect put into a page by a style (as a careless change of the CSS would) must be
// found by the rules above, not only on a fixture built for the rule.
test.describe('the rules find a defect on a real page', () => {
    // The defect is a style put into the page: the policy of the app would refuse an inline style, so it is let through.
    test.use({
        locale: 'de-DE',
        hasTouch: true,
        isMobile: true,
        bypassCSP: true,
    });

    const mutations: Array<{
        name: string;
        path: (ids: Ids) => string;
        css: string;
        found: (found: Awaited<ReturnType<typeof measurePhone>>) => string[];
    }> = [
        {
            name: 'a value squeezed into a column of 44 px (users)',
            path: () => '/users',
            css: '.tr-card-title, .tr-card-value { width: 44px !important; flex: none !important; overflow-wrap: anywhere; }',
            found: (f) => f.crushed,
        },
        {
            name: 'text cut off by overflow hidden (users)',
            path: () => '/users',
            css: '.tr-card { overflow: hidden !important; white-space: nowrap !important; }',
            found: (f) => f.clipped,
        },
        {
            name: 'a select that grows with its longest option (audit log)',
            path: () => '/audit',
            css: '.tr-filters select { max-width: none !important; width: max-content !important; min-width: 700px !important; }',
            found: (f) => f.page,
        },
    ];

    for (const mutation of mutations) {
        test(mutation.name, async ({ page }) => {
            await prepare(page, phones[0]);
            await page.goto(mutation.path(ids), { waitUntil: 'networkidle' });
            const before = mutation.found(await measurePhone(page));
            expect(before, 'the page is clean before the defect').toEqual([]);
            await page.addStyleTag({ content: mutation.css });
            expect(
                mutation.found(await measurePhone(page)).length,
                'the rule finds the defect',
            ).toBeGreaterThan(0);
        });
    }
});
