// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support/test';

// A refused code has to stay on its field with the message. The page comes back with new props after the refusal,
// and it once set the way of the challenge back to the default, which took field and message away. The focus belongs
// in that field, which reads the message as its description: also on a narrow phone with its keyboard open.

test.use({ locale: 'de-DE' });

/** Signed in, with the second factor not yet proved: the application asks for it. */
async function challenged(page: Page, role: 'operator' | 'colleague') {
    await page.goto(`/_testing/login/${role}?unproved=1`);
    await page.waitForURL('**/mfa/challenge');
}

async function refusedOnItsField(page: Page, field: Locator) {
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(field).toBeFocused();
    await expect(field).toHaveAccessibleDescription(/\S/);
    await expect(field).toBeInViewport({ ratio: 1 });
    await expect(page.locator('.tr-field-error')).toBeInViewport({ ratio: 1 });
}

for (const viewport of [
    { width: 1280, height: 900 },
    { width: 360, height: 360 },
]) {
    test.describe(`at ${viewport.width}×${viewport.height}`, () => {
        test.use({ viewport });

        test('a wrong recovery code stays on its field and says so', async ({
            page,
        }) => {
            await challenged(page, 'operator');
            await page
                .getByRole('button', {
                    name: 'Wiederherstellungscode verwenden',
                })
                .click();
            const field = page.getByRole('textbox', {
                name: 'Wiederherstellungscode',
            });
            await field.fill('abcde-fghjk');
            await page.getByRole('button', { name: 'Weiter' }).click();

            await refusedOnItsField(page, field);
        });

        for (const send of ['the button', 'Enter']) {
            test(`a wrong code of the app, sent with ${send}, stays on its field and says so`, async ({
                page,
            }) => {
                await challenged(page, 'colleague');
                await page
                    .getByRole('button', {
                        name: 'Code aus der Authenticator-App verwenden',
                    })
                    .click();
                const field = page.getByRole('textbox', {
                    name: 'Code aus der Authenticator-App',
                });
                await field.fill('000000');
                // With Enter the focus never left the field, and a screen reader reads a description when the focus
                // arrives: the field has to be arrived at again. Counted from here, after the typing.
                await field.evaluate((element) =>
                    element.addEventListener('focus', () => {
                        element.dataset.arrivals = String(
                            Number(element.dataset.arrivals ?? 0) + 1,
                        );
                    }),
                );
                if (send === 'Enter') {
                    await field.press('Enter');
                } else {
                    await page.getByRole('button', { name: 'Weiter' }).click();
                }

                await refusedOnItsField(page, field);
                await expect(field).toHaveAttribute('data-arrivals', '1');
            });
        }
    });
}
