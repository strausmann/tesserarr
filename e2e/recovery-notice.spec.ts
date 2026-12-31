// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import { signInAs } from './support/gate';

// The account page after a recovery (ADR-0037): what is switched off, allowing one again, on a narrow screen.

test.use({ locale: 'de-DE', viewport: { width: 360, height: 640 } });

test('lists the switched-off ways and allows one again', async ({ page }) => {
    await signInAs(page, 'recovered');
    await page.goto('/account');
    const notice = page.getByRole('region', {
        name: 'Das Konto wurde wiederhergestellt',
    });
    await expect(notice.getByText('das Passwort')).toBeVisible();
    await expect(notice.getByText('Plex', { exact: true })).toBeVisible();
    await expect(
        notice.getByRole('button', { name: 'Durchgesehen' }),
    ).toHaveCount(0);
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow).toBeLessThanOrEqual(0);
    // What to check is on this page: every link lands on its section.
    for (const [link, id] of [
        ['Passkeys, App und Wiederherstellungscodes', 'h-passkeys'],
        ['E-Mail-Adresse', 'h-email'],
        ['PGP-Schlüssel', 'h-pgp'],
    ]) {
        await expect(
            notice.getByRole('link', { name: link, exact: true }),
        ).toHaveAttribute('href', `#${id}`);
        await expect(page.locator(`#${id}`)).toBeVisible();
    }

    await notice
        .getByRole('button', { name: 'Wieder erlauben: das Passwort' })
        .click();

    await expect(
        notice.getByRole('button', { name: 'Wieder erlauben: das Passwort' }),
    ).toHaveCount(0);
    await expect(
        notice.getByRole('button', { name: 'Wieder erlauben: Plex' }),
    ).toBeVisible();
});
