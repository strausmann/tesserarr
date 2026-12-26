// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request } from '@playwright/test';
import { test } from './support/test';
import { openByAddress } from './support/artboard';
import { signInAs } from './support/gate';

// Removing an account (issue #284, ADR-0025): the question names what goes, the account disappears from the list, its
// open session is over, and the audit log still names it by its username.

test.use({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });

test('an operator removes an account, and the log keeps its username', async ({
    page,
    baseURL,
}) => {
    const leaver = await request.newContext({ baseURL });
    await leaver.get('/_testing/login/leaver');
    expect((await leaver.get('/shared')).url()).toContain('/shared');

    await signInAs(page, 'operator');
    await page.goto('/users');
    await openByAddress(
        page,
        'a[href*="/users/"]:has-text("E2E Leaver"):visible',
    );

    // This instance takes no account addresses: no field, and the page says where to allow them.
    await expect(
        page.getByRole('textbox', { name: 'E-Mail-Adresse von E2E Leaver' }),
    ).toHaveCount(0);
    await expect(
        page.getByText('Einstellungen → Anmeldung', { exact: false }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Nutzer entfernen' }).click();
    const question = page.getByRole('dialog', {
        name: 'E2E Leaver entfernen?',
    });
    await expect(question).toContainText(
        'Offene Einladungen, die widerrufen werden: 0',
    );
    await question.getByRole('button', { name: 'Endgültig entfernen' }).click();

    await expect(page).toHaveURL(/\/users$/);
    await expect(page.getByText('Konto e2e-leaver entfernt.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'E2E Leaver' })).toHaveCount(0);

    // Its session is over: the page it could open sends it to the sign-in.
    expect((await leaver.get('/shared')).url()).toContain('/login');
    await leaver.dispose();

    await page.goto('/audit');
    // In the entries, and as a choice of the filter "who".
    await expect(
        page
            .getByText('e2e-leaver (entfernt)')
            .filter({ visible: true })
            .first(),
    ).toBeVisible();
    await expect(
        page.locator('option', { hasText: 'e2e-leaver (entfernt)' }),
    ).toHaveCount(1);
});
