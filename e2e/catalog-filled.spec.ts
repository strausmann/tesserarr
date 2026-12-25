// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import { assertStateElements } from './support/artboard';
import { catalog } from './support/artboards/catalog';
import { catalogPhone } from './support/artboards/catalog-phone';
import { signInAs } from './support/gate';
import { PREFIX, createShare, removeShares } from './support/keyboard-cases';
import { label, labelWith } from './support/lang';

// The filled states of the catalogue (Catalog.dc.html, Catalog-Phone.dc.html, issue #285): the e2e image holds a
// media folder with 75 titles under 25 initial letters (docker/Dockerfile, `/srv/media-test/titles`), so the list, the
// jump bar and "Weitere 50 laden" have something to show. The names of the test data start with PREFIX, so that a
// run that was interrupted leaves nothing the next one trips over.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test.describe.configure({ timeout: 150_000 });

const share = `${PREFIX} share filled`;

async function readTitles(page: import('@playwright/test').Page) {
    await createShare(page, share, 'titles');
    await page
        .getByRole('link', {
            name: labelWith('media_shares.rules', 'name', share),
        })
        .and(page.locator('.tr-row-link'))
        .click();
    await expect(page).toHaveURL(/\/media-shares\/\d+\/grants$/);
    await page.getByRole('button', { name: label('grants.rescan') }).click();
}

/** Opens the catalogue on the share and reloads until the read index has its first titles (the read runs in the worker). */
async function openFilledCatalogue(page: import('@playwright/test').Page) {
    const first = page
        .getByRole('list', { name: label('catalog.titles') })
        .getByRole('listitem')
        .first();
    await expect(async () => {
        await page.goto('/catalog');
        const shares = page.getByRole('combobox', {
            name: label('catalog.share'),
        });
        if ((await shares.count()) > 0) {
            await shares.selectOption({ label: share });
        }
        await expect(first).toBeVisible({ timeout: 3_000 });
    }).toPass({ timeout: 90_000 });
}

test.afterEach(async ({ page }) => {
    await signInAs(page, 'operator');
    await removeShares(page);
});

test('the catalogue lists the titles, jumps to a letter and loads 50 more', async ({
    page,
}) => {
    await signInAs(page, 'operator');
    await removeShares(page);
    await readTitles(page);
    await openFilledCatalogue(page);

    const list = page.getByRole('list', { name: label('catalog.titles') });
    await expect(list.getByRole('listitem')).toHaveCount(50, {
        timeout: 60_000,
    });
    // Catalog.dc.html, the filled state.
    await assertStateElements(page, 'filled', catalog.inState!.filled);
    await expect(
        page.getByRole('navigation', { name: label('catalog.letters') }),
    ).toBeVisible();

    await page.getByRole('button', { name: label('catalog.more') }).click();
    await expect(list.getByRole('listitem')).toHaveCount(75);
    await expect(
        page.getByRole('button', { name: label('catalog.more') }),
    ).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
    });

    test('the magnifier opens the search over every share, Escape closes the hits, then the dialog', async ({
        page,
    }) => {
        await signInAs(page, 'operator');
        await removeShares(page);
        await page.setViewportSize({ width: 1440, height: 900 });
        await readTitles(page);
        await page.setViewportSize({ width: 390, height: 844 });
        await openFilledCatalogue(page);
        await expect(
            page
                .getByRole('list', { name: label('catalog.titles') })
                .getByRole('listitem')
                .first(),
        ).toBeVisible({ timeout: 60_000 });

        // Catalog-Phone.dc.html, the filled state.
        await assertStateElements(page, 'filled', catalogPhone.inState!.filled);

        // The field of the page is not on a phone: the magnifier of the top bar is the one search.
        await expect(
            page.getByRole('searchbox', { name: label('catalog.search') }),
        ).toHaveCount(0);
        await page
            .locator('header')
            .getByRole('button', { name: label('search.open') })
            .click();
        const dialog = page.getByRole('dialog', {
            name: label('search.catalog.label'),
        });
        const field = dialog.getByRole('searchbox');
        await field.fill('Show');
        const hits = dialog.locator('.tr-search-hit');
        await expect(hits.first()).toBeVisible();

        // The update notice floats over the page, but under an open search: the dialog is a child of the top bar.
        await expect
            .poll(() =>
                page.evaluate(() => {
                    const notice = document.createElement('div');
                    notice.className = 'tr-update-toast';
                    notice.textContent = 'probe';
                    document.body.append(notice);
                    const box = notice.getBoundingClientRect();
                    const top = document.elementFromPoint(
                        box.x + box.width / 2,
                        box.y + box.height / 2,
                    );
                    notice.remove();

                    return top?.closest('.tr-dialog-layer') !== null;
                }),
            )
            .toBe(true);

        // 75 folders match "Show": the dialog says that the list is cut, above the hits, and the field and "Cancel"
        // stay in reach when the list is scrolled to its end.
        await expect(dialog.locator('.tr-search-more')).toBeInViewport();
        await hits.last().scrollIntoViewIfNeeded();
        await expect(field).toBeInViewport({ ratio: 1 });
        await expect(
            dialog.getByRole('button', { name: label('common.cancel') }),
        ).toBeInViewport({ ratio: 1 });
        await expect(dialog.locator('[aria-live]').first()).toContainText(
            /Treffer/,
        );

        // The first Escape closes the list of hits, the second closes the dialog.
        await page.keyboard.press('Escape');
        await expect(hits).toHaveCount(0);
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
    });
});
