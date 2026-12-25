// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { openByAddress } from './support/artboard';
import { expect, test } from './support/test';

// The way the states of the artboards open a detail page (openByAddress), against two stand-in pages: a list whose
// link swaps the page without a load and starts that page's request at once (as Inertia does), and the page itself.
// No instance is needed. A click followed by a reload aborts that request, and the gate counts it as a failure
// ("Rules of a share", CI, net::ERR_ABORTED).

const origin = 'http://pages.example.invalid';
const load = `fetch('/rows')`;

test('opens what a link points to without a request that the next load aborts', async ({
    page,
}) => {
    await page.route(`${origin}/**`, async (route) => {
        const path = new URL(route.request().url()).pathname;
        if (path === '/rows') {
            // Slow enough to be in flight for whatever comes right after a click.
            await new Promise((done) => setTimeout(done, 500));

            return route.fulfill({ json: [] });
        }
        const body =
            path === '/list'
                ? `<a href="/detail" onclick="event.preventDefault(); history.pushState({}, '', '/detail'); ${load}">open</a>`
                : `<p>detail</p><script>${load}</script>`;

        return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><link rel="icon" href="data:,">${body}`,
        });
    });
    await page.goto(`${origin}/list`);
    const failed: string[] = [];
    page.on('requestfailed', (request) => failed.push(request.url()));

    const rows = page.waitForResponse(`${origin}/rows`);
    await openByAddress(page, 'a');
    await rows;

    expect(page.url()).toBe(`${origin}/detail`);
    expect(failed).toEqual([]);
});
