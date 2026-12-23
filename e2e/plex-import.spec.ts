// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { signInAs } from './support/gate';

// Media shares from Plex libraries (task 22b, MediaShare-FromPlex.dc.html). The Plex server is a stub
// (e2e/plex-stub/nginx.conf, E2E_PLEX_URL): two libraries with /data/media/a and /data/media/b, as Plex sees them.
// The image holds /srv/media-test/a|b|c. Nothing is ticked on its own; the pair /data/media -> /srv/media-test is
// taught once and then translates the other folder.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 1000 } });

const stub = process.env.E2E_PLEX_URL ?? 'http://plex-stub.invalid:32400';

async function connectPlex(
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

async function removeConnection(page: Page, name: string) {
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

test('an operator takes over two libraries, teaches one path pair and the second folder follows', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await connectPlex(page, 'Plex Import E2E', stub);

    await page.goto('/media-shares/new');
    await expect(
        page.getByRole('heading', { name: 'Plex Import E2E' }),
    ).toBeVisible();
    // Nothing is ticked on its own, and the bar says so.
    await expect(
        page.locator('.tr-plexrow input[type=checkbox]:checked'),
    ).toHaveCount(0);
    await expect(page.getByText('Nichts ausgewählt')).toBeVisible();

    const rowA = page.locator('.tr-plexrow', { hasText: '/data/media/a' });
    const rowB = page.locator('.tr-plexrow', { hasText: '/data/media/b' });
    await rowA
        .getByRole('checkbox', { name: /Ordner \/data\/media\/a übernehmen/ })
        .check();
    await rowA.getByLabel('Pfad in Tesserarr').fill('/srv/media-test/a');
    // The pair is offered for every folder under /data/media, and taken.
    await expect(
        rowA.getByText('/data/media', { exact: true }).first(),
    ).toBeVisible();
    await expect(rowA).toHaveAttribute('data-state', 'readable');
    await expect(rowB.getByLabel('Pfad in Tesserarr')).toHaveValue(
        '/srv/media-test/b',
    );

    await rowB
        .getByRole('checkbox', { name: /Ordner \/data\/media\/b übernehmen/ })
        .check();
    await expect(rowB).toHaveAttribute('data-state', 'readable');
    await page.getByRole('button', { name: '2 Freigaben anlegen' }).click();

    await expect(page).toHaveURL(/\/media-shares$/);
    await expect(page.getByRole('row', { name: /Serien/ })).toBeVisible();
    await expect(page.getByRole('row', { name: /Filme/ })).toBeVisible();
    await expect(
        page
            .getByRole('row', { name: /Serien/ })
            .getByText('/srv/media-test/a', { exact: true }),
    ).toBeVisible();

    // The pair was remembered: a second visit shows both folders as "Schon Freigabe" and the pair listed.
    await page.goto('/media-shares/new');
    await expect(page.getByText('Gemerkte Pfad-Zuordnungen (1)')).toBeVisible();
    await expect(
        page.locator('.tr-plexrow[data-state="already_share"]'),
    ).toHaveCount(2);

    for (const name of ['Serien', 'Filme']) {
        await page.goto('/media-shares');
        await page.getByRole('button', { name: `${name} entfernen` }).click();
        await page
            .getByRole('dialog', { name: `${name} entfernen?` })
            .getByRole('button', { name: `${name} entfernen` })
            .click();
        await expect(
            page.getByRole('row', { name: new RegExp(name) }),
        ).toHaveCount(0);
    }
    await page.goto('/media-shares/new');
    await page.getByText('Gemerkte Pfad-Zuordnungen (1)').click();
    await page
        .getByRole('button', { name: /Zuordnung \/data\/media entfernen/ })
        .click();
    await expect(page.getByText('Gemerkte Pfad-Zuordnungen')).toHaveCount(0);
    await removeConnection(page, 'Plex Import E2E');
});

test('a Plex server that does not answer shows its own error and the way to the form by hand', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    // A slow save: whether the token is stored must not depend on the speed of the machine.
    await page.route(/\/admin\/connections\/[a-z0-9-]+$/, async (route) => {
        if (route.request().method() === 'PUT') {
            await new Promise((resolve) => setTimeout(resolve, 1500));
        }
        await route.continue();
    });
    await connectPlex(
        page,
        'Plex Down E2E',
        'http://plex-down.example.invalid:32400',
        true,
    );

    try {
        await page.goto('/media-shares/new');
        const alert = page.getByRole('alert');
        await expect(alert).toBeVisible();
        await expect(alert).toContainText('Nicht erreichbar');
        // The page does not name the address that failed.
        await expect(page.locator('body')).not.toContainText(
            'plex-down.example.invalid',
        );
        await expect(
            alert.getByRole('button', { name: 'Erneut versuchen' }),
        ).toBeVisible();

        await alert.getByRole('button', { name: 'Von Hand anlegen' }).click();
        await expect(page.locator('#tr-media-share-create')).toBeVisible();
    } finally {
        // The connection never outlives the test: a left-over one changes the pages every later test opens.
        await removeConnection(page, 'Plex Down E2E');
    }
});
