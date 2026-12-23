// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * Removes a media share the way a person does it since issue #282: the removal is not an action of a row, it sits in
 * the danger zone of the page the row opens (the rules of the share). The names are the German ones the specs run in.
 */
export async function removeShareByName(
    page: Page,
    name: string,
): Promise<void> {
    await page.goto('/media-shares');
    // The name of the row; the chevron beside it carries the same accessible name.
    await page
        .getByRole('link', { name: `Regeln von ${name}` })
        .and(page.locator('.tr-row-link'))
        .click();
    await page.getByRole('button', { name: `${name} entfernen` }).click();
    await page
        .getByRole('dialog', { name: `${name} entfernen?` })
        .getByRole('button', { name: `${name} entfernen` })
        .click();
    await expect(page).toHaveURL(/\/media-shares$/);
    await expect(page.getByRole('row', { name: new RegExp(name) })).toHaveCount(
        0,
    );
}
