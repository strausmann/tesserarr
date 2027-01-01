// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import {
    local,
    useLocalhost,
    virtualAuthenticator,
} from './support/passkey-device';
import { expect, test } from './support/test';

// An account that holds as many passkeys as it may is refused before the device makes another one, and the refusal is
// where the person is looking: the list is longer than any screen. The short window is a phone with its on-screen
// keyboard open.

useLocalhost();

test.use({ locale: 'de-DE' });

for (const viewport of [
    { width: 1280, height: 900 },
    { width: 360, height: 780 },
    { width: 360, height: 360 },
]) {
    test(`one passkey too many is refused in sight at ${viewport.width}×${viewport.height}, and no device is asked`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        const { cdp, authenticatorId } = await virtualAuthenticator(page);
        await page.goto(`${local}/_testing/login/full`);
        await page.goto(`${local}/account`);

        const add = page.getByRole('button', { name: 'Passkey hinzufügen' });
        // At the lower edge, where a button that was scrolled to with the keyboard stands.
        await add.evaluate((element) =>
            element.scrollIntoView({ block: 'end' }),
        );
        await add.click();

        const refusal = page.getByRole('alert').filter({ hasText: '20' });
        await expect(refusal).toBeInViewport({ ratio: 1 });
        await expect(add).toBeVisible();
        const { credentials } = await cdp.send('WebAuthn.getCredentials', {
            authenticatorId,
        });
        expect(credentials).toHaveLength(0);
    });
}
