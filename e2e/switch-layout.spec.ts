// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { fileURLToPath } from 'node:url';
import { expect, test } from './support/test';

// The three kinds of choice keep their own look: the switch (a track with a knob, label beside it), the checkbox
// row, the frameless group and the card of the choice buttons. Read from the source stylesheet (its component rules
// are plain CSS), so no instance is needed.

const stylesheet = fileURLToPath(
    new URL('../resources/css/app.css', import.meta.url),
);

const tokens = fileURLToPath(
    new URL('../resources/css/tokens.css', import.meta.url),
);

const markup = `
    <label class="tr-check"><input type="checkbox" role="switch" class="tr-switch"><span>Nur mit Problemen</span></label>
    <label class="tr-check"><input type="checkbox"><span>Zustellung erlauben</span></label>
    <fieldset class="tr-choice-group"><legend>Sprache</legend></fieldset>
    <button type="button" class="tr-card-choice">Passkey</button>`;

test.beforeEach(async ({ page }) => {
    await page.setContent(markup);
    // The border of a card is a token: without the tokens it would not be drawn at all.
    await page.addStyleTag({ path: tokens });
    await page.addStyleTag({ path: stylesheet });
});

test('a switch is a track with a knob that moves, its label beside it', async ({
    page,
}) => {
    const control = page.getByRole('switch', { name: 'Nur mit Problemen' });

    await expect(control).toHaveCSS('appearance', 'none');
    await expect(control).toHaveCSS('width', '44px');
    await expect(control).toHaveCSS('height', '26px');
    await expect(control).toHaveCSS('background-position', '3px 50%');
    // By keyboard, as a checkbox.
    await control.focus();
    await page.keyboard.press('Space');
    await expect(control).toBeChecked();
    await expect(control).toHaveCSS('background-position', '21px 50%');
});

test('a switch does not move for a person who asked for less motion', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    await expect(page.getByRole('switch')).toHaveCSS(
        'transition-duration',
        '0s',
    );
});

test('only the choice card has a frame', async ({ page }) => {
    for (const row of await page.locator('label.tr-check').all()) {
        await expect(row).toHaveCSS('flex-direction', 'row');
        await expect(row).toHaveCSS('border-top-style', 'none');
        await expect(row).toHaveCSS('min-height', '44px');
    }
    await expect(page.locator('fieldset')).toHaveCSS(
        'border-top-style',
        'none',
    );
    await expect(page.locator('button')).toHaveCSS('border-top-style', 'solid');
});
