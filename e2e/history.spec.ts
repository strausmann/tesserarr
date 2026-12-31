// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { connect, createServer } from 'node:net';
import type { Server, Socket } from 'node:net';
import { expect, test } from './support/test';
import type { Page } from '@playwright/test';

// What the Back button shows after signing out, or after another account took over the browser: never a page of the
// account before. Run in Chromium and Firefox (playwright.config.ts).
//
// Both ways an installation is reached: over a secure context (here localhost, through a forward, as e2e/login.spec.ts
// does) Inertia encrypts what it keeps in the history and the key is dropped; over plain http it cannot, and no kept
// page is shown at all (resources/js/lib/history-guard.ts).
const base = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080');
const plain = base.origin;
const secure = 'http://localhost:8080';
let forward: Server | null = null;
// Firefox keeps its connections to the forward open: they are ended with it, or closing it would wait for them.
const sockets = new Set<Socket>();

test.use({ locale: 'de-DE' });

test.beforeAll(async () => {
    if (base.hostname === 'localhost' || base.hostname === '127.0.0.1') {
        return;
    }
    forward = createServer((client) => {
        sockets.add(client);
        client.on('close', () => sockets.delete(client));
        const upstream = connect(Number(base.port || 80), base.hostname);
        client.pipe(upstream).pipe(client);
        upstream.on('error', () => client.destroy());
        client.on('error', () => upstream.destroy());
    });
    await new Promise<void>((resolve) =>
        forward?.listen(8080, '127.0.0.1', resolve),
    );
});

test.afterAll(async () => {
    sockets.forEach((socket) => socket.destroy());
    await new Promise<void>((resolve) =>
        forward ? forward.close(() => resolve()) : resolve(),
    );
});

/** Signs in under that address: the cookie belongs to the host the browser used. */
const signInAt = async (page: Page, origin: string, role: string) => {
    const response = await page.goto(`${origin}/_testing/login/${role}`);
    expect(response?.ok(), `sign-in as ${role} through /_testing/login`).toBe(
        true,
    );
};

/** The heading of the list of accounts, a page of the operator only. */
const accounts = (page: Page) =>
    page.getByRole('heading', { level: 1, name: 'Nutzer' });

/** What the history entry holds: `sealed` (encrypted), `clear`, or nothing. */
const kept = (page: Page) =>
    page.evaluate(() => {
        const state = history.state as { page?: unknown } | null;

        if (!state?.page) {
            return 'none';
        }

        return state.page instanceof ArrayBuffer ? 'sealed' : 'clear';
    });

/** The operator's list of accounts, and a second page, both reached inside the application. */
async function readAccounts(page: Page, origin: string): Promise<void> {
    await page.goto(`${origin}/login`);
    await signInAt(page, origin, 'operator');
    await page.goto(`${origin}/users`);
    await expect(accounts(page)).toBeVisible();
    await page.locator('a[href$="/account"]:visible').first().click();
    await expect(page).toHaveURL(`${origin}/account`);
}

for (const [context, origin, form] of [
    ['a secure context', secure, 'sealed'],
    ['plain http', plain, 'clear'],
] as const) {
    test.describe(`over ${context}`, () => {
        test.skip(
            origin === plain &&
                (base.hostname === 'localhost' ||
                    base.hostname === '127.0.0.1'),
            'the instance under test is a secure context itself',
        );

        test('Back shows the page before while signed in', async ({ page }) => {
            await readAccounts(page, origin);
            expect(await kept(page)).toBe(form);

            await page.goBack();

            await expect(page).toHaveURL(`${origin}/users`);
            await expect(accounts(page)).toBeVisible();
        });

        test('Back shows nothing of the account after signing out', async ({
            page,
        }) => {
            await readAccounts(page, origin);
            await page.getByRole('button', { name: 'Abmelden' }).click();
            await expect(page).toHaveURL(`${origin}/login`);

            // Every entry behind the sign-in is asked of the server again, which sends somebody without a session to
            // the sign-in. (Over https Inertia may leave the address of the entry in place while it shows it.)
            for (const path of ['/account', '/users']) {
                const asked = page.waitForResponse(`${origin}${path}`);
                await page.goBack();
                await asked;
                await page.waitForLoadState('networkidle');
                await expect(
                    page.getByRole('heading', { level: 1, name: 'Anmelden' }),
                ).toBeVisible();
                await expect(accounts(page)).toHaveCount(0);
            }
        });

        test('Back in a second tab shows nothing once the account signed out in the first', async ({
            context,
            page,
        }) => {
            await readAccounts(page, origin);
            const other = await context.newPage();
            await other.goto(`${origin}/account`);
            await other.getByRole('button', { name: 'Abmelden' }).click();
            await expect(other).toHaveURL(`${origin}/login`);
            await signInAt(other, origin, 'friend');
            await other.waitForLoadState('networkidle');

            const asked = page.waitForResponse(`${origin}/users`);
            await page.goBack();
            await asked;
            await page.waitForLoadState('networkidle');

            await expect(accounts(page)).toHaveCount(0);
        });

        test('Back into a page left before the sign-out in another tab shows nothing of the account', async ({
            context,
            page,
        }) => {
            await readAccounts(page, origin);
            await page.goto('about:blank');
            const other = await context.newPage();
            await other.goto(`${origin}/account`);
            await other.getByRole('button', { name: 'Abmelden' }).click();
            await expect(other).toHaveURL(`${origin}/login`);

            for (const path of ['/account', '/users']) {
                const asked = page.waitForResponse(`${origin}${path}`);
                await page.goBack();
                await asked;
                await page.waitForLoadState('networkidle');
                await expect(accounts(page)).toHaveCount(0);
            }
        });

        test('Back into a page left before another account signed in shows nothing of the one before', async ({
            page,
        }) => {
            await readAccounts(page, origin);
            await expect(page.getByText('E2E Operator').first()).toBeVisible();
            await page.goto('about:blank');
            // The friend may open the same address: the server answers it, for the friend.
            await signInAt(page, origin, 'friend');
            await page.goto('about:blank');

            // Back over the friend's page to the operator's entry of /account, in one step: the page in between may
            // still be reloading itself, which cancels a following step back (Firefox, NS_BINDING_CANCELLED_OLD_LOAD).
            await page.evaluate(() => history.go(-3));
            await page.waitForURL(`${origin}/account`);
            await page.waitForLoadState('networkidle');

            await expect(page.getByText('E2E Friend').first()).toBeAttached();
            await expect(page.getByText('E2E Operator')).toHaveCount(0);
        });

        test('an answer that arrives after the sign-out in another tab is not left on the screen', async ({
            browserName,
            context,
            page,
        }) => {
            // Playwright's Firefox does not hand an Inertia answer of its own making to the page over localhost (the
            // visit ends as a network error, also without any delay). Chromium and Firefox over http cover the case.
            test.skip(browserName === 'firefox' && origin === secure);
            await page.goto(`${origin}/login`);
            await signInAt(page, origin, 'operator');
            await page.goto(`${origin}/account`);
            // The server answers for the account at once; the browser gets the answer only later.
            let deliver = () => {};
            const held = new Promise<void>((resolve) => (deliver = resolve));
            let answered = () => {};
            const fetched = new Promise<void>(
                (resolve) => (answered = resolve),
            );
            await page.route(`${origin}/users`, async (route) => {
                if (!route.request().headers()['x-inertia']) {
                    return route.continue();
                }
                const response = await route.fetch();
                // Read now: Firefox lets go of a response that is held for long.
                // Passed on as the server wrote it, with the headers Inertia reads and no others: Firefox refuses a
                // copy of all of them. Read now, it lets go of a response that is held for long.
                const body = await response.text();
                answered();
                await held;
                await route.fulfill({
                    status: response.status(),
                    headers: {
                        'content-type': 'application/json',
                        'x-inertia': 'true',
                    },
                    body,
                });
            });
            await page.locator('a[href$="/users"]:visible').first().click();
            await fetched;

            const other = await context.newPage();
            await other.goto(`${origin}/account`);
            await other.getByRole('button', { name: 'Abmelden' }).click();
            await expect(other).toHaveURL(`${origin}/login`);
            deliver();

            await expect(
                page.getByRole('heading', { level: 1, name: 'Anmelden' }),
            ).toBeVisible();
            await expect(accounts(page)).toHaveCount(0);
        });

        test('Back into a page left before the server ended the sign-in shows nothing of the account', async ({
            context,
            page,
        }) => {
            await readAccounts(page, origin);
            await page.goto('about:blank');
            await context.clearCookies();

            for (const path of ['/account', '/users']) {
                const asked = page.waitForResponse(`${origin}${path}`);
                await page.goBack();
                await asked;
                await page.waitForLoadState('networkidle');
                await expect(accounts(page)).toHaveCount(0);
            }
        });

        test('Back shows nothing of the account before once another one signed in', async ({
            page,
        }) => {
            await readAccounts(page, origin);
            await signInAt(page, origin, 'friend');
            await page.waitForLoadState('networkidle');

            // Back to the operator's entries: the friend may not see the list of accounts.
            await page.goBack();
            await page.goBack();
            await page.waitForLoadState('networkidle');

            await expect(accounts(page)).toHaveCount(0);
        });
    });
}
