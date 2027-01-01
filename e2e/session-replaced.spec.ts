// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import type { APIResponse, Page, Request, Route } from '@playwright/test';

// A request and the change of the session id cross (ADR-0043): a confirmation or a sign-in gives the session a new
// id while a reload or an action of the page is on its way. The requests are held and let go in a set order, never
// after a time. Signing in once more stands for the change: it gives the session a new id, as a confirmation does.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });
test.describe.configure({ timeout: 90_000 });

const signIn = (remember: boolean) =>
    `/_testing/login/operator${remember ? '?remember=1' : ''}`;

const sessionCookie = async (page: Page) =>
    (await page.context().cookies()).find((c) => c.name.endsWith('session'))
        ?.value;

/** The id changes: another request of this browser, whose cookie the browser has from now on. */
async function changeId(page: Page): Promise<void> {
    const answer = await page.request.get(signIn(false), { maxRedirects: 0 });
    expect(answer.status()).toBe(302);
}

/** Sends the held request with the cookies it had when the page sent it, whatever the browser holds by now. */
async function sendAsBefore(
    route: Route,
    headers: Record<string, string>,
): Promise<APIResponse> {
    const answer = await route.fetch({ headers, maxRedirects: 0 });
    await route.fulfill({ response: answer });

    return answer;
}

/** Runs `handle` for the first `times` requests that match; every other one goes its way. */
async function hold(
    page: Page,
    url: string,
    matches: (request: Request) => boolean,
    times: number,
    handle: (route: Route, headers: Record<string, string>) => Promise<void>,
): Promise<void> {
    let left = times;
    await page.route(url, async (route) => {
        if (left === 0 || !matches(route.request())) {
            return route.fallback();
        }
        left -= 1;
        await handle(route, await route.request().allHeaders());
    });
}

const isReload = (request: Request) =>
    request.headers()['x-inertia-partial-component'] !== undefined;

/** The status page without a live connection, so that it offers to ask now. */
async function openStatus(page: Page, remember: boolean): Promise<void> {
    await page.routeWebSocket(/\/app\//, (socket) => socket.close());
    await page.goto(signIn(remember));
    await page.goto('/status');
    // The refused socket first counts as connecting; the button appears once the page asks for itself.
    await expect(
        page.getByRole('button', { name: 'Jetzt abfragen' }),
    ).toBeVisible({ timeout: 40_000 });
}

const askNow = (page: Page) =>
    page.getByRole('button', { name: 'Jetzt abfragen' }).click();

/** The statuses the page's reloads were answered with. */
function reloadStatuses(page: Page): number[] {
    const statuses: number[] = [];
    page.on('response', (response) => {
        if (isReload(response.request())) {
            statuses.push(response.status());
        }
    });

    return statuses;
}

async function stillSignedIn(page: Page): Promise<void> {
    const me = await page.request.get('/api/v1/app/me', {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'tesserarr',
        },
    });
    expect(me.status()).toBe(200);
}

for (const remember of [false, true]) {
    const name = remember ? 'with "remember me"' : 'without "remember me"';

    test(`a reload that arrives after the id changed is sent once more, ${name}`, async ({
        page,
    }) => {
        await openStatus(page, remember);
        const statuses = reloadStatuses(page);
        let changed: string | undefined;
        await hold(page, '**/status', isReload, 1, async (route, headers) => {
            await changeId(page);
            changed = await sessionCookie(page);
            await sendAsBefore(route, headers);
        });

        await askNow(page);

        await expect.poll(() => statuses).toEqual([409, 200]);
        // The late one put no session of its own into the browser, and nothing was opened or left.
        expect(await sessionCookie(page)).toBe(changed);
        expect(new URL(page.url()).pathname).toBe('/status');
        await expect(page.locator('iframe')).toHaveCount(0);
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await stillSignedIn(page);
    });

    test(`an answer to a reload that comes after the id changed leaves the cookie, ${name}`, async ({
        page,
    }) => {
        await openStatus(page, remember);
        const statuses = reloadStatuses(page);
        let changed: string | undefined;
        let sent: string | undefined = 'not answered';
        await hold(page, '**/status', isReload, 1, async (route, headers) => {
            // The server answers before the id changes; the browser hears of it after.
            const answer = await route.fetch({ headers, maxRedirects: 0 });
            sent = answer.headers()['set-cookie'];
            await changeId(page);
            changed = await sessionCookie(page);
            await route.fulfill({ response: answer });
        });

        await askNow(page);

        await expect.poll(() => statuses).toEqual([200]);
        expect(sent).toBeUndefined();
        expect(await sessionCookie(page)).toBe(changed);
        await askNow(page);
        await expect.poll(() => statuses).toEqual([200, 200]);
        await stillSignedIn(page);
    });
}

/** The satellites page with the dialog filled in; registering is an action over the session API. */
async function fillRegistration(page: Page, satellite: string): Promise<void> {
    await page.goto(signIn(false));
    await page.goto('/satellites');
    await page
        .getByRole('button', { name: 'Satellit registrieren', exact: true })
        .click();
    await page
        .getByRole('dialog', { name: 'Satellit registrieren' })
        .getByLabel('Name des Satelliten')
        .fill(satellite);
}

const isRegistration = (request: Request) => request.method() === 'POST';

test('an action that arrives after the id changed is sent once more and happens once', async ({
    page,
}) => {
    const satellite = `late-${Date.now() % 100000}`;
    await fillRegistration(page, satellite);
    const statuses: number[] = [];
    page.on('response', (response) => {
        if (response.url().endsWith('/api/v1/app/satellites')) {
            statuses.push(response.status());
        }
    });
    await hold(
        page,
        '**/api/v1/app/satellites',
        isRegistration,
        1,
        async (route, headers) => {
            await changeId(page);
            await sendAsBefore(route, headers);
        },
    );

    await page.getByLabel('Name des Satelliten').press('Enter');

    await expect(
        page.getByRole('heading', {
            name: `Satellit „${satellite}“ registriert`,
        }),
    ).toBeVisible();
    expect(statuses).toEqual([409, 201]);

    // Leave the list as it was for the specs that follow.
    await page.goto('/satellites');
    // The detail panel holds the button; other specs leave their satellites in the list.
    await page
        .getByRole('row', { name: new RegExp(satellite) })
        .getByRole('link', { name: satellite, exact: true })
        .click();
    await page
        .getByRole('button', { name: `Satellit ${satellite} widerrufen` })
        .click();
    await page
        .getByRole('dialog', { name: `Satellit „${satellite}“ widerrufen?` })
        .getByRole('button', { name: 'Jetzt widerrufen' })
        .click();
    await expect(
        page.getByRole('row', { name: new RegExp(satellite) }),
    ).toContainText('Widerrufen');
});

test('an action refused twice says that nothing happened and keeps what was typed', async ({
    page,
}) => {
    await fillRegistration(page, 'twice-refused');
    let before: Record<string, string> | undefined;
    let sent = 0;
    await hold(
        page,
        '**/api/v1/app/satellites',
        isRegistration,
        2,
        async (route, headers) => {
            if (before === undefined) {
                before = headers;
                await changeId(page);
            }
            sent += 1;
            // Both tries arrive with the old cookie.
            await sendAsBefore(route, { ...headers, cookie: before.cookie });
        },
    );

    await page.getByLabel('Name des Satelliten').press('Enter');

    await expect(page.getByText('deshalb ist nichts passiert')).toBeVisible();
    expect(sent).toBe(2);
    await expect(page.getByLabel('Name des Satelliten')).toHaveValue(
        'twice-refused',
    );
    expect(new URL(page.url()).pathname).toBe('/satellites');
    await expect(page.locator('iframe')).toHaveCount(0);
});
