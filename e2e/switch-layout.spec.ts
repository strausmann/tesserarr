// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { fileURLToPath } from 'node:url';
import { expect, test } from './support/test';

// A switch is one row: the control, its label beside it, no card around it. The card look of the choice buttons of
// an invitation (`.tr-choice`) must not reach it. Read from the source stylesheet (its component rules are plain CSS),
// so no instance is needed.

const stylesheet = fileURLToPath(
    new URL('../resources/css/app.css', import.meta.url),
);

test('a switch has its label beside it and no frame', async ({ page }) => {
    await page.setContent(
        '<label class="tr-choice"><input type="checkbox" role="switch"><span>Nur mit Problemen</span></label>',
    );
    await page.addStyleTag({ path: stylesheet });
    const label = page.locator('label');

    await expect(label).toHaveCSS('flex-direction', 'row');
    await expect(label).toHaveCSS('align-items', 'center');
    await expect(label).toHaveCSS('border-top-style', 'none');
    await expect(label).toHaveCSS('min-height', '44px');
});
