// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { BrowserContext, Page } from '@playwright/test';
import { signInAs } from './support/gate';

// The API reference at /docs/api (Scalar, config/scalar.php) talks to this
// instance only (#136, L6). The bundle names `*.scalar.com` and other hosts
// (fonts, a proxy, telemetry, an agent); the configuration switches them off,
// and only a real browser shows that nothing is left: every request of the
// page is recorded, at rest and while it is used (search, an operation, the
// "Test request" window with a request sent, the colour theme, the schemas).
//
// What counts as foreign: any http, https, ws or wss address whose host is not
// the instance's own. `data:` and `blob:` stay in the browser. Links a person
// may follow ("Open API Client", "Powered by Scalar") are `<a>` elements that
// load nothing; they are not requests and not part of this test.
//
// The instance has no `/api/v1` operation yet, so the reference shows only its
// introduction. The test that uses the reference therefore answers the
// document's address with a small document of its own (same origin, one
// operation, one schema): the page asks for it as it asks for the real one,
// and every control that needs an operation has one to work on.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

const base = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080');

const DOCUMENT = {
    openapi: '3.1.0',
    info: { title: 'Tesserarr API', version: '1.0.0' },
    servers: [{ url: '/api/v1' }],
    tags: [{ name: 'Health' }],
    paths: {
        '/ping': {
            get: {
                tags: ['Health'],
                operationId: 'ping',
                summary: 'Ping the instance',
                responses: {
                    '200': {
                        description: 'Pong',
                        content: {
                            'application/json': {
                                schema: { $ref: '#/components/schemas/Pong' },
                            },
                        },
                    },
                },
            },
        },
    },
    components: {
        schemas: {
            Pong: { type: 'object', properties: { ok: { type: 'boolean' } } },
        },
    },
};

/** Records the address of every request and every WebSocket of every page of the context. */
function recordAddresses(context: BrowserContext, page: Page): string[] {
    const seen: string[] = [];
    context.on('request', (request) => seen.push(request.url()));
    page.on('websocket', (socket) => seen.push(socket.url()));

    return seen;
}

/** The hosts the page reached that are not the instance's own, in the order met, each once. */
function foreignHosts(addresses: string[]): string[] {
    const hosts = new Set<string>();
    for (const address of addresses) {
        const url = new URL(address);
        if (
            ['http:', 'https:', 'ws:', 'wss:'].includes(url.protocol) &&
            url.host !== base.host
        ) {
            hosts.add(url.host);
        }
    }

    return [...hosts];
}

/** What the markup loads: a `<link>` (a preconnect makes no request the recorder could see) or an element with a `src`. */
async function loadedByMarkup(page: Page): Promise<string[]> {
    const named = await page.evaluate(() =>
        [...document.querySelectorAll('[src], link[href]')].map(
            (el) => el.getAttribute('src') ?? el.getAttribute('href') ?? '',
        ),
    );

    return named
        .filter((value) => /^(https?:)?\/\//.test(value))
        .map((value) => new URL(value, base.origin).href);
}

test('records a request to a foreign host (the recorder can fail)', async ({
    browser,
}) => {
    const context = await browser.newContext({ locale: 'de-DE' });
    const page = await context.newPage();
    await signInAs(page, 'friend');
    const seen = recordAddresses(context, page);

    // Not reachable from the test network; the request is recorded when it is made.
    await page.evaluate(() =>
        fetch('https://foreign.example.invalid/beacon', {
            mode: 'no-cors',
        }).catch(() => undefined),
    );
    await page.evaluate(
        () =>
            new Promise<void>((resolve) => {
                const socket = new WebSocket(
                    'ws://socket.example.invalid/live',
                );
                socket.onerror = () => resolve();
                socket.onclose = () => resolve();
            }),
    );

    expect(foreignHosts(seen)).toEqual([
        'foreign.example.invalid',
        'socket.example.invalid',
    ]);
    await context.close();
});

test('the API reference sends no request to a foreign host when it opens', async ({
    browser,
}) => {
    const context = await browser.newContext({ locale: 'de-DE' });
    const page = await context.newPage();
    await signInAs(page, 'friend');
    const seen = recordAddresses(context, page);

    await page.goto('/docs/api', { waitUntil: 'networkidle' });

    // First what matters: a page that cannot load its bundle from elsewhere names the host here, before
    // anything below complains about a page that did not render.
    expect(
        foreignHosts(await loadedByMarkup(page)),
        'hosts the markup loads from',
    ).toEqual([]);
    expect(foreignHosts(seen), 'hosts other than the instance').toEqual([]);

    // And the page really is the reference: its bundle and the instance's own document were fetched from the instance.
    await expect(page.locator('#app')).toContainText('Tesserarr API');
    expect(seen).toContain(`${base.origin}/build/scalar/standalone.js`);
    expect(seen).toContain(`${base.origin}/docs/api/openapi.json`);
    await context.close();
});

test('the API reference sends no request to a foreign host while it is used', async ({
    browser,
}) => {
    test.setTimeout(60_000);
    const context = await browser.newContext({ locale: 'de-DE' });
    const page = await context.newPage();
    await signInAs(page, 'friend');
    await page.route('**/docs/api/openapi.json', (route) =>
        route.fulfill({ json: DOCUMENT }),
    );
    const seen = recordAddresses(context, page);

    await page.goto('/docs/api', { waitUntil: 'networkidle' });
    await expect(
        page.getByRole('link', { name: /^Ping the instance/ }),
    ).toBeVisible();

    // The search: open, type, close.
    await page.getByRole('button', { name: /^Open Search/ }).click();
    await page.keyboard.type('ping');
    await page.waitForLoadState('networkidle');
    await page.keyboard.press('Escape');

    // An operation of the sidebar, its schema, and the schemas section.
    await page.getByRole('link', { name: /^Ping the instance/ }).click();
    await page.getByText('Show Schema', { exact: true }).first().click();
    await page.getByRole('button', { name: 'Open Group - Schemas' }).click();
    await page.waitForLoadState('networkidle');

    // The colour theme.
    await page.getByRole('button', { name: 'Set dark mode' }).click();
    await page.waitForLoadState('networkidle');

    // "Test request": the window opens and a request is sent. It goes to this instance (and is answered
    // there: not signed in with a token, so with an error), never through a proxy of the reference.
    await page.getByRole('button', { name: /^Test Request/ }).click();
    const client = page.getByRole('dialog', { name: 'API Client' });
    await expect(client).toBeVisible();
    await client
        .getByRole('button', { name: 'Send get request to /api/v1/ping' })
        .click();
    const ping = `${base.origin}/api/v1/ping`;
    // Until the request has gone somewhere: to the instance, or (a fault) to another host.
    await expect
        .poll(() => seen.includes(ping) || foreignHosts(seen).length > 0)
        .toBe(true);
    await page.waitForLoadState('networkidle');
    await client.getByRole('button', { name: 'Close Client' }).click();

    expect(
        foreignHosts(await loadedByMarkup(page)),
        'hosts the markup loads from',
    ).toEqual([]);
    expect(foreignHosts(seen), 'hosts other than the instance').toEqual([]);
    expect(seen, 'the request went to the instance').toContain(ping);
    await context.close();
});
