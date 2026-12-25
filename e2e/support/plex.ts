// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Page } from '@playwright/test';
import { expect } from './test';

/** The Plex server of the browser tests (e2e/plex-stub/nginx.conf). */
export const plexStub =
    process.env.E2E_PLEX_URL ?? 'http://plex-stub.invalid:32400';

/** Makes a Plex connection through its pages, in German. */
export async function connectPlex(
    page: Page,
    name: string,
    address: string,
    saveAnyway = false,
) {
    await page.goto('/admin/connections/new/plex');
    await page.getByRole('textbox', { name: 'Anzeigename' }).fill(name);
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill(address);
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await expect(
        page.getByRole('heading', { name: name, level: 1 }),
    ).toBeVisible();
    await page.getByLabel('Plex-Token').fill('e2e-token');
    await page.getByRole('button', { name: 'Speichern' }).first().click();
    if (saveAnyway) {
        // A server that does not answer fails the test of the values; the token is kept on request only.
        await page.getByRole('button', { name: 'Trotzdem speichern' }).click();
    }
    // The save is done when the page says the token is stored. Without this the next navigation cancels a save
    // that is still on its way: the connection stays without a token, and the import page then (rightly) asks
    // for a new sign-in instead of naming an unreachable server.
    await expect(page.getByText('Angemeldet seit')).toBeVisible();
}

export async function removeConnection(page: Page, name: string) {
    await page.goto('/connections');
    await page
        .getByRole('link', { name: new RegExp(name) })
        .first()
        .click();
    await page
        .getByRole('button', { name: 'Verbindung entfernen' })
        .first()
        .click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Jetzt entfernen' })
        .click();
    await expect(page).toHaveURL(/\/connections$/);
}
