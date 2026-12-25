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

for (const theme of ['light', 'dark'] as const) {
    test(`a switch that is on has 3:1 against the panel and against its knob (${theme})`, async ({
        page,
    }) => {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            theme === 'dark',
        );
        const control = page.getByRole('switch');
        await control.check();
        // The colours change in a transition of 160 ms.
        await page.waitForTimeout(400);

        const ratios = await control.evaluate((element) => {
            const rgb = (text: string) =>
                text
                    .match(/rgb\(([^)]+)\)/)![1]!
                    .split(',')
                    .map(Number);
            const luminance = (c: number[]) => {
                const [r, g, b] = c.map((v) =>
                    v / 255 <= 0.03928
                        ? v / 255 / 12.92
                        : ((v / 255 + 0.055) / 1.055) ** 2.4,
                );

                return 0.2126 * r! + 0.7152 * g! + 0.0722 * b!;
            };
            const contrast = (a: number[], b: number[]) => {
                const [hi, lo] = [luminance(a), luminance(b)].sort(
                    (x, y) => y - x,
                );

                return (hi! + 0.05) / (lo! + 0.05);
            };
            const probe = document.createElement('div');
            probe.style.color = 'var(--tr-surface)';
            document.body.append(probe);
            const panel = rgb(getComputedStyle(probe).color);
            probe.remove();
            const style = getComputedStyle(element);
            const track = rgb(style.backgroundColor);

            return {
                knob: contrast(rgb(style.backgroundImage), track),
                // The outline is what shows against the panel where the track itself is too pale.
                panel: Math.max(
                    contrast(track, panel),
                    style.boxShadow === 'none'
                        ? 1
                        : contrast(rgb(style.boxShadow), panel),
                ),
            };
        });

        expect(ratios.knob).toBeGreaterThanOrEqual(3);
        expect(ratios.panel).toBeGreaterThanOrEqual(3);
    });
}

test('a switch does not move for a person who asked for less motion', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    await expect(page.getByRole('switch')).toHaveCSS(
        'transition-duration',
        '0s',
    );
});

const long =
    'Den eigenen zweiten Faktor von Tesserarr verlangen. Empfohlen, weil die Anmeldung beim Anbieter nicht sagt, ob ein zweiter Faktor benutzt wurde.';

const groups = [
    { row: 'tr-check', type: 'radio', attributes: '', size: ['24px', '24px'] },
    {
        row: 'tr-choice-option',
        type: 'radio',
        attributes: '',
        size: ['20px', '20px'],
    },
    {
        row: 'tr-check',
        type: 'checkbox',
        attributes: '',
        size: ['24px', '24px'],
    },
    {
        row: 'tr-check',
        type: 'checkbox',
        attributes: 'role="switch" class="tr-switch"',
        size: ['44px', '26px'],
    },
] as const;

for (const { row, type, attributes, size } of groups) {
    test(`every ${attributes === '' ? type : 'switch'} of a ${row} group keeps its size and stands at the first line`, async ({
        page,
    }) => {
        await page.setViewportSize({ width: 320, height: 700 });
        const label = (text: string) =>
            `<label class="${row}"><input type="${type}" name="g" ${attributes}><span>${text}</span></label>`;
        await page.setContent(
            `<div style="display:flex;flex-direction:column;align-items:flex-start">${label('Kurz')}${label(long)}</div>`,
        );
        await page.addStyleTag({ path: tokens });
        await page.addStyleTag({ path: stylesheet });

        for (const control of await page.locator('input').all()) {
            await expect(control).toHaveCSS('width', size[0]);
            await expect(control).toHaveCSS('height', size[1]);
        }
        // The middle of the control beside the middle of the first line of its text.
        const offsets = await page.locator('label').evaluateAll((rows) =>
            rows.map((element) => {
                const text = document.createRange();
                text.selectNodeContents(element.querySelector('span')!);
                const line = text.getClientRects()[0]!;
                const box = element
                    .querySelector('input')!
                    .getBoundingClientRect();

                return Math.abs(
                    box.top + box.height / 2 - (line.top + line.height / 2),
                );
            }),
        );
        for (const offset of offsets) {
            expect(offset).toBeLessThanOrEqual(2);
        }
    });
}

test('long choices of the mail policy stand in rows on a phone', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.setContent(
        `<div class="tr-seg tr-seg--rows"><button type="button" class="tr-seg-option">Unverschlüsselt senden</button><button type="button" class="tr-seg-option">Nicht senden</button></div>`,
    );
    await page.addStyleTag({ path: tokens });
    await page.addStyleTag({ path: stylesheet });

    const [first, second] = await Promise.all(
        (await page.locator('button').all()).map((b) => b.boundingBox()),
    );
    expect(second!.y).toBeGreaterThanOrEqual(first!.y + first!.height);
    expect(second!.width).toBe(first!.width);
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
