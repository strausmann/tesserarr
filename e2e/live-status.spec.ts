// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';
import { signInAs } from './support/gate';

// Live updates (task 22; Status.dc.html, Status-Mobile.dc.html, Satellites.dc.html): a change that reaches the
// central instance shows on an open page without a reload, over the private channel of Reverb; without a socket
// the page asks the server every 30 seconds. The image runs Reverb and a queue worker next to the web server
// (scripts/e2e/run.sh); the browser reaches Reverb through the web server, under /app.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

const live = (page: Page, mode: 'live' | 'polling' | 'connecting') =>
    page.locator(`[data-live="${mode}"]`);

/** Registers a satellite through the page and returns its token (shown once). */
async function register(page: Page, name: string): Promise<string> {
    await page
        .getByRole('button', { name: 'Satellit registrieren', exact: true })
        .click();
    const dialog = page.getByRole('dialog', { name: 'Satellit registrieren' });
    await dialog.getByLabel('Name des Satelliten').fill(name);
    await dialog.getByLabel('Name des Satelliten').press('Enter');
    await expect(
        page.getByRole('heading', {
            name: `Satellit „${name}“ registriert`,
        }),
    ).toBeVisible();

    const text =
        (await page.getByLabel('Satelliten-Token').textContent()) ?? '';
    const token = text.match(/\d+\|tsr_\S+/)?.[0];
    expect(token, 'the token the page shows once').toBeTruthy();

    return token as string;
}

/** What a satellite sends every 30 seconds; the token is the only credential. */
async function heartbeat(request: APIRequestContext, token: string) {
    const response = await request.post('/api/v1/satellite/heartbeat', {
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
        data: {
            protocol: 1,
            version: '0.1.0',
            capabilities: ['probe'],
            roots: [],
            active_job_ids: [],
            finished_job_ids: [],
        },
    });
    expect(response.status()).toBe(204);
}

/** Ends the satellite, so a later test starts with an empty list. */
async function revoke(page: Page, name: string) {
    await page
        .getByRole('button', { name: `Satellit ${name} widerrufen` })
        .click();
    await page
        .getByRole('dialog', { name: `Satellit „${name}“ widerrufen?` })
        .getByRole('button', { name: 'Jetzt widerrufen' })
        .click();
    await expect(
        page.getByRole('row', { name: new RegExp(name) }),
    ).toContainText('Widerrufen');
}

test('a heartbeat turns a waiting satellite online without a reload, within 5 seconds', async ({
    page,
    request,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/satellites');
    await expect(live(page, 'live')).toBeVisible();
    await expect(live(page, 'live')).toHaveText('Live');

    const token = await register(page, 'Live Cellar');
    const row = page.getByRole('row', { name: /Live Cellar/ });
    await expect(row).toContainText('Wartet auf erste Meldung');

    // A mark on the window: a reload would take it away.
    await page.evaluate(() => {
        (window as unknown as { __noReload: boolean }).__noReload = true;
    });
    await heartbeat(request, token);

    await expect(row).toContainText('Online', { timeout: 5_000 });
    expect(
        await page.evaluate(
            () => (window as unknown as { __noReload?: boolean }).__noReload,
        ),
    ).toBe(true);

    await revoke(page, 'Live Cellar');
});

test('without the socket it asks the server, and still follows within 40 seconds', async ({
    page,
    request,
}) => {
    test.setTimeout(120_000);
    // The socket is refused as if Reverb were not there: the page must say so and poll.
    await page.routeWebSocket(/\/app\//, (socket) => {
        void socket.close();
    });
    await signInAs(page, 'operator');
    await page.goto('/satellites');
    await expect(live(page, 'polling')).toBeVisible({ timeout: 40_000 });
    await expect(live(page, 'polling')).toHaveText(
        'Live getrennt – aktualisiert alle 30 s',
    );

    const token = await register(page, 'Poll Garage');
    const row = page.getByRole('row', { name: /Poll Garage/ });
    await expect(row).toContainText('Wartet auf erste Meldung');
    await heartbeat(request, token);

    await expect(row).toContainText('Online', { timeout: 40_000 });

    await revoke(page, 'Poll Garage');
});

test('the status page follows a connection test on another page', async ({
    page,
    context,
}) => {
    test.setTimeout(90_000);
    await signInAs(page, 'operator');
    // A Plex without a token is saved untested (it gets its token by signing in, which needs the saved connection),
    // so there is a state to change: saving anything else tests it first.
    await page.goto('/admin/connections/new/plex');
    await page.getByRole('textbox', { name: 'Anzeigename' }).fill('Plex Live');
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill('https://plex.example.invalid:32400');
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await expect(
        page.getByRole('heading', { name: 'Plex Live', level: 1 }),
    ).toBeVisible();

    const status = await context.newPage();
    await status.goto('/status');
    await expect(live(status, 'live')).toBeVisible();
    const row = status.getByRole('row', { name: /Plex Live/ });
    await expect(row).toContainText('Noch nicht getestet');

    await page.getByRole('button', { name: 'Verbindung testen' }).click();
    await expect(
        page
            .getByRole('region', { name: 'Verbindungstest' })
            .getByRole('status'),
    ).toContainText('Schlüssel abgelehnt', {
        timeout: 20_000,
    });

    // Without a token Plex refuses: the state changed, and the other page knows without a reload.
    await expect(row).toContainText('Schlüssel abgelehnt', { timeout: 5_000 });
    // The row names the state, not the address (the hint text of the form is no row).
    await expect(row).not.toContainText('example.invalid');
    await status.close();

    await page
        .getByRole('button', { name: 'Verbindung entfernen' })
        .first()
        .click();
    await page
        .getByRole('dialog', { name: 'Plex Live entfernen?' })
        .getByRole('button', { name: 'Jetzt entfernen' })
        .click();
    await expect(page).toHaveURL(/\/connections$/);
});

test('refuses a channel the account has no permission for, and says nothing live', async ({
    page,
}) => {
    // A friend has neither status.view nor satellites.manage: the pages are closed to them, and so is the channel.
    await signInAs(page, 'friend');
    expect((await page.goto('/status'))?.status()).toBe(403);

    const refused = await page.request.post('/broadcasting/auth', {
        form: { socket_id: '1234.5678', channel_name: 'private-status' },
    });
    expect([302, 403, 419]).toContain(refused.status());
    expect(await refused.text()).not.toContain('tesserarr-e2e-key');
});

test('the status page shows how it stays current, on a phone as well, with the keyboard open', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    // 390 x 520: a phone with the on-screen keyboard open.
    await page.setViewportSize({ width: 390, height: 520 });
    await page.goto('/status');

    await expect(
        page.getByRole('heading', { name: 'Status', level: 1 }),
    ).toBeVisible();
    // On a phone the sign is in the top bar, once; the one of the content is for the wide layout.
    const bar = page.locator('[data-live-bar="live"]');
    await expect(bar).toBeVisible();
    await expect(bar).toHaveText('Live');
    await expect(live(page, 'live')).toBeHidden();
    // Nothing sticks out sideways.
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);

    await page.setViewportSize({ width: 1440, height: 900 });
    await expect(page.getByRole('heading', { name: 'Dienste' })).toBeVisible();
    await expect(live(page, 'live')).toBeVisible();
    await expect(bar).toBeHidden();
});
