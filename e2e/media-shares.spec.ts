// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { signInAs } from './support/gate';

// The media shares page (task 17, Shares.dc.html, "Medienfreigaben"): create
// with a readable folder, refuse one that cannot be read without naming what
// the file system said, rename, remove after asking; a friend is refused. The
// folder is one the image holds (the application's public folder).

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test('an operator creates, renames and removes a media share', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await page.goto('/media-shares/new');

    // Without a Plex connection the page opens on the form by hand.
    const create = page.locator('#tr-media-share-create');
    await create.getByLabel('Name der Freigabe').fill('E2E Filme');
    await create
        .getByLabel('Ordner auf diesem Server')
        .fill('/srv/nothing-here');
    await create
        .getByRole('button', { name: 'Medienfreigabe anlegen' })
        .click();

    // A folder that cannot be read: said in words, the path not repeated.
    const refusal = create.getByText(
        'Tesserarr kann diesen Ordner nicht lesen.',
    );
    await expect(refusal).toBeVisible();
    await expect(refusal).not.toContainText('nothing-here');

    // A folder of the application is closed for shares, in words and without the path.
    await create.getByLabel('Ordner auf diesem Server').fill('/app/public');
    await create
        .getByRole('button', { name: 'Medienfreigabe anlegen' })
        .click();
    await expect(
        create.getByText('Dieser Ordner kann nicht freigegeben werden', {
            exact: false,
        }),
    ).toBeVisible();

    // Enter in the last field sends the form, like the button does.
    await create
        .getByLabel('Ordner auf diesem Server')
        .fill('/srv/media-test/a/');
    await create.getByLabel('Ordner auf diesem Server').press('Enter');

    const row = page.getByRole('row', { name: /E2E Filme/ });
    await expect(row).toBeVisible();
    // Stored clean: no trailing slash.
    await expect(
        row.getByText('/srv/media-test/a', { exact: true }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'E2E Filme umbenennen' }).click();
    const rename = page.getByRole('dialog', { name: 'E2E Filme umbenennen' });
    await expect(rename.getByLabel('Ordner auf diesem Server')).toHaveCount(0);
    await rename.getByLabel('Name der Freigabe').fill('E2E Kino');
    await rename.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.getByRole('row', { name: /E2E Kino/ })).toBeVisible();

    await page.getByRole('button', { name: 'E2E Kino entfernen' }).click();
    const remove = page.getByRole('dialog', { name: 'E2E Kino entfernen?' });
    await remove.getByRole('button', { name: 'E2E Kino entfernen' }).click();
    await expect(page.getByRole('row', { name: /E2E Kino/ })).toHaveCount(0);
});

test('a name that exists is refused in words', async ({ page }) => {
    await signInAs(page, 'operator');
    for (const [attempt, root] of [
        [1, '/srv/media-test/b'],
        [2, '/srv/media-test/c'],
    ] as const) {
        await page.goto('/media-shares/new');
        const form = page.locator('#tr-media-share-create');
        await form.getByLabel('Name der Freigabe').fill('E2E Doppelt');
        await form.getByLabel('Ordner auf diesem Server').fill(root);
        await form
            .getByRole('button', { name: 'Medienfreigabe anlegen' })
            .click();
        if (attempt === 1) {
            await expect(
                page.getByRole('row', { name: /E2E Doppelt/ }),
            ).toBeVisible();
        }
        if (attempt === 2) {
            await expect(
                form.getByText(
                    'Eine Medienfreigabe mit diesem Namen gibt es schon.',
                ),
            ).toBeVisible();
        }
    }

    await page.goto('/media-shares');
    await page.getByRole('button', { name: 'E2E Doppelt entfernen' }).click();
    await page
        .getByRole('dialog', { name: 'E2E Doppelt entfernen?' })
        .getByRole('button', { name: 'E2E Doppelt entfernen' })
        .click();
    await expect(page.getByRole('row', { name: /E2E Doppelt/ })).toHaveCount(0);
});

test('the same folder is refused for a second share', async ({ page }) => {
    await signInAs(page, 'operator');
    await page.goto('/media-shares/new');
    const form = page.locator('#tr-media-share-create');
    await form.getByLabel('Name der Freigabe').fill('E2E Eins');
    await form.getByLabel('Ordner auf diesem Server').fill('/srv/media-test/b');
    await form.getByRole('button', { name: 'Medienfreigabe anlegen' }).click();
    await expect(page.getByRole('row', { name: /E2E Eins/ })).toBeVisible();

    await page.goto('/media-shares/new');
    await form.getByLabel('Name der Freigabe').fill('E2E Zwei');
    await form.getByLabel('Ordner auf diesem Server').fill('/srv/media-test/b');
    await form.getByRole('button', { name: 'Medienfreigabe anlegen' }).click();
    await expect(
        form.getByText('Eine Medienfreigabe zeigt schon auf diesen Ordner.'),
    ).toBeVisible();

    await page.goto('/media-shares');
    await page.getByRole('button', { name: 'E2E Eins entfernen' }).click();
    await page
        .getByRole('dialog', { name: 'E2E Eins entfernen?' })
        .getByRole('button', { name: 'E2E Eins entfernen' })
        .click();
    await expect(page.getByRole('row', { name: /E2E Eins/ })).toHaveCount(0);
});

test('a friend does not get the page', async ({ page }) => {
    await signInAs(page, 'friend');

    const refused = await page.goto('/media-shares');

    expect(refused?.status()).toBe(403);
});
