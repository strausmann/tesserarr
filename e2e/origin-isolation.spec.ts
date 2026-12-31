// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createServer as createHttpServer } from 'node:http';
import { connect, createServer } from 'node:net';
import type { Server, Socket } from 'node:net';
import type { BrowserContext, Page } from '@playwright/test';
import { expect, test } from './support/test';
import { signInAs } from './support/gate';
import {
    instance,
    newInvitation,
    newSubject,
    personAtPortal,
    pickPortal,
    removePortalAccounts,
    setHeaderSignIn,
} from './support/header-portal';

// What a page of another origin can do to this instance, in a real browser:
// keep a handle on a window it opened (Cross-Origin-Opener-Policy), load an
// answer (Cross-Origin-Resource-Policy), and send the browser to the header
// entry to change the account. Runs in Chromium and in Firefox.

test.use({ locale: 'de-DE' });

// The opener policy counts on a trustworthy origin only: the instance is
// reached on localhost through a forward, as in login.spec.ts. The page of
// "somebody else" comes from a server of the test on another port (a public
// made-up origin is kept from reaching localhost by the browser itself).
const base = new URL(instance);
const local = 'http://localhost:8080';
const ELSEWHERE = 'http://127.0.0.1:8090';
const ELSEWHERE_TOO = 'http://localhost:8090';
const sockets = new Set<Socket>();
let forward: Server | null = null;
let other: ReturnType<typeof createHttpServer> | null = null;

function track(socket: Socket): void {
    sockets.add(socket);
    socket.on('close', () => sockets.delete(socket));
}

test.beforeAll(async () => {
    forward = createServer((client) => {
        const upstream = connect(Number(base.port || 80), base.hostname);
        track(client);
        track(upstream);
        client.pipe(upstream).pipe(client);
        upstream.on('error', () => client.destroy());
        client.on('error', () => upstream.destroy());
    });
    other = createHttpServer((_request, response) => {
        response.setHeader('Content-Type', 'text/html');
        response.end('<title>x</title><link rel="icon" href="data:,">');
    });
    other.on('connection', track);
    await new Promise<void>((resolve) =>
        forward?.listen(8080, '127.0.0.1', resolve),
    );
    await new Promise<void>((resolve) =>
        other?.listen(8090, '127.0.0.1', resolve),
    );
});

test.afterAll(async () => {
    // Open keep-alive connections would hold close() back.
    const closed = [forward, other].map(
        (server) =>
            new Promise<void>((resolve) =>
                server ? server.close(() => resolve()) : resolve(),
            ),
    );
    for (const socket of sockets) {
        socket.destroy();
    }
    await Promise.all(closed);
});

async function elsewhere(context: BrowserContext): Promise<Page> {
    const page = await context.newPage();
    await page.goto(`${ELSEWHERE}/`);

    return page;
}

/** Whether the opener has lost its handle once the opened window shows `url`. */
async function handleLost(
    context: BrowserContext,
    url: string,
): Promise<boolean> {
    const opener = await elsewhere(context);
    const popup = context.waitForEvent('page');
    await opener.evaluate((target) => {
        (window as unknown as { opened: Window | null }).opened =
            window.open(target);
    }, url);
    await (await popup).waitForLoadState('load');

    return opener.evaluate(
        () =>
            (window as unknown as { opened: Window | null }).opened?.closed ??
            true,
    );
}

test('a window another origin opened is cut off from it', async ({
    context,
}) => {
    // The comparison: another origin without the header keeps the handle.
    expect(await handleLost(context, `${ELSEWHERE_TOO}/`)).toBe(false);
    expect(await handleLost(context, `${local}/login`)).toBe(true);
});

test('another origin cannot load an answer of the application', async ({
    context,
}) => {
    const page = await elsewhere(context);
    const loads = (url: string): Promise<boolean> =>
        page.evaluate(
            (target) =>
                fetch(target, { mode: 'no-cors' }).then(
                    () => true,
                    () => false,
                ),
            url,
        );

    // The comparison: a server without the header answers such a request.
    expect(await loads(`${ELSEWHERE_TOO}/`)).toBe(true);
    expect(await loads(`${local}/api/v1/app/version`)).toBe(false);
});

/** A page of another origin posts a form to the instance; the status of the answer. */
async function foreignPost(
    context: BrowserContext,
    url: string,
): Promise<number> {
    const page = await elsewhere(context);
    const answered = page.waitForResponse(url);
    await page.evaluate((action) => {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = action;
        document.body.append(form);
        form.submit();
    }, url);
    const status = (await answered).status();
    await page.close();

    return status;
}

async function sessionCookie(context: BrowserContext): Promise<string> {
    const cookies = await context.cookies(local);

    return cookies.find((c) => c.name.endsWith('-session'))?.value ?? '';
}

test('a form of another origin does not sign anybody out', async ({
    browser,
}) => {
    const context = await browser.newContext({
        baseURL: local,
        locale: 'de-DE',
    });
    const page = await context.newPage();
    await signInAs(page, 'friend');
    const before = await sessionCookie(context);
    expect(before).not.toBe('');

    expect(await foreignPost(context, `${local}/logout`)).toBe(419);

    expect(await sessionCookie(context)).toBe(before);
    await page.goto('/account');
    await expect(page.getByText('e2e-friend').first()).toBeVisible();

    // A link from there still arrives signed in: the browser sends the cookie with a navigation.
    const from = await elsewhere(context);
    await from.evaluate((target) => {
        window.location.href = target;
    }, `${local}/account`);
    await expect(from.getByText('e2e-friend').first()).toBeVisible();
    await context.close();
});

test('a form of another origin does not drop what a guest holds', async ({
    browser,
}) => {
    const context = await browser.newContext({
        baseURL: local,
        locale: 'de-DE',
    });
    const page = await context.newPage();
    await page.goto('/login');
    const before = await sessionCookie(context);
    expect(before).not.toBe('');

    expect(await foreignPost(context, `${local}/login`)).toBe(419);

    // The session a redemption is held in (App\Invitations\Reservation) is the same one.
    expect(await sessionCookie(context)).toBe(before);
    await context.close();
});

test.describe('the header entry and a signed-in account', () => {
    test.skip(
        pickPortal === '',
        'no test portal (E2E_HEADER_PICK_URL is not set)',
    );

    const CONTINUE = 'Mit deiner Portal-Anmeldung weiter';

    test.beforeAll(async ({ browser }) => {
        await setHeaderSignIn(browser, true);
    });

    test.afterAll(async ({ browser, playwright }) => {
        const request = await playwright.request.newContext();
        try {
            await removePortalAccounts(request);
        } finally {
            await request.dispose();
        }
        await setHeaderSignIn(browser, false);
    });

    test('a link from elsewhere changes nothing until the person confirms', async ({
        browser,
        request,
    }) => {
        // The portal's person has an account of their own ...
        const subject = newSubject();
        const link = await newInvitation(request, 'access');
        const own = await personAtPortal(browser, subject);
        const first = await own.newPage();
        await first.goto(`${pickPortal}${link}`);
        await first.getByRole('button', { name: CONTINUE }).click();
        await expect(first).toHaveURL(`${pickPortal}/shared`);
        await own.close();

        // ... and the browser is signed in as somebody else.
        const context = await browser.newContext({
            baseURL: pickPortal,
            locale: 'de-DE',
        });
        await context.addCookies([
            { name: 'e2e_portal_subject', value: subject, url: pickPortal },
        ]);
        const page = await context.newPage();
        await signInAs(page, 'friend');

        // A page of another origin sends the browser to the entry.
        const other = await elsewhere(context);
        await other.evaluate((target) => {
            window.location.href = target;
        }, `${pickPortal}/auth/header`);

        await expect(
            other.getByRole('button', { name: 'Konto wechseln' }),
        ).toBeVisible();
        await page.goto('/account');
        await expect(page.getByText('e2e-friend').first()).toBeVisible();

        await page.goto('/auth/header');
        await page
            .getByRole('link', { name: 'Bei diesem Konto bleiben' })
            .click();
        await page.goto('/account');
        await expect(page.getByText('e2e-friend').first()).toBeVisible();

        await page.goto('/auth/header');
        await page.getByRole('button', { name: 'Konto wechseln' }).click();
        await expect(page).toHaveURL(`${pickPortal}/shared`);
        await page.goto('/account');
        await expect(page.getByText(`Portal ${subject}`).first()).toBeVisible();
        await context.close();
    });
});
