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
    await page.goto('/media-shares');

    await page.getByRole('button', { name: 'Medienfreigabe anlegen' }).click();
    const create = page.getByRole('dialog', { name: 'Medienfreigabe anlegen' });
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

    // Enter in the last field sends the form, like the button does.
    await create.getByLabel('Ordner auf diesem Server').fill('/app/public/');
    await create.getByLabel('Ordner auf diesem Server').press('Enter');

    const row = page.getByRole('row', { name: /E2E Filme/ });
    await expect(row).toBeVisible();
    // Stored clean: no trailing slash.
    await expect(row.getByText('/app/public', { exact: true })).toBeVisible();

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
    await page.goto('/media-shares');
    for (const attempt of [1, 2]) {
        await page
            .getByRole('button', { name: 'Medienfreigabe anlegen' })
            .click();
        const dialog = page.getByRole('dialog', {
            name: 'Medienfreigabe anlegen',
        });
        await dialog.getByLabel('Name der Freigabe').fill('E2E Doppelt');
        await dialog.getByLabel('Ordner auf diesem Server').fill('/app/public');
        await dialog
            .getByRole('button', { name: 'Medienfreigabe anlegen' })
            .click();
        if (attempt === 1) {
            // The dialog is gone with the new row: the next click finds one button.
            await expect(
                page.getByRole('row', { name: /E2E Doppelt/ }),
            ).toBeVisible();
            await expect(dialog).toHaveCount(0);
        }
        if (attempt === 2) {
            await expect(
                dialog.getByText(
                    'Eine Medienfreigabe mit diesem Namen gibt es schon.',
                ),
            ).toBeVisible();
            await dialog.getByRole('button', { name: 'Abbrechen' }).click();
        }
    }

    await page.getByRole('button', { name: 'E2E Doppelt entfernen' }).click();
    await page
        .getByRole('dialog', { name: 'E2E Doppelt entfernen?' })
        .getByRole('button', { name: 'E2E Doppelt entfernen' })
        .click();
    await expect(page.getByRole('row', { name: /E2E Doppelt/ })).toHaveCount(0);
});

test('a friend does not get the page', async ({ page }) => {
    await signInAs(page, 'friend');

    const refused = await page.goto('/media-shares');

    expect(refused?.status()).toBe(403);
});
