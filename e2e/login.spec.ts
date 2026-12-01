// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { CDPSession, Page } from '@playwright/test';
import { signInAs } from './support/gate';

// Sign-in with a passkey end to end (task 11): an invitation is redeemed with
// a new passkey of Chromium's virtual authenticator (user verification on),
// then the account signs in with it on the sign-in page. The e2e app runs on
// http under its container name; Chromium treats exactly that origin as
// secure so WebAuthn is available, as it is under https in production.
const base = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080';

test.use({
    launchOptions: {
        args: [`--unsafely-treat-insecure-origin-as-secure=${base}`],
    },
    locale: 'de-DE',
});

async function virtualAuthenticator(page: Page): Promise<CDPSession> {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });

    return cdp;
}

async function newInvitationLink(page: Page): Promise<string> {
    await signInAs(page, 'operator');
    const link = await page.evaluate(async () => {
        const cookie = document.cookie
            .split('; ')
            .find((c) => c.startsWith('XSRF-TOKEN='));
        const response = await fetch('/api/v1/app/invitations', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'tesserarr',
                'X-XSRF-TOKEN': decodeURIComponent(
                    (cookie ?? '').slice('XSRF-TOKEN='.length),
                ),
            },
            body: JSON.stringify({ days: 1 }),
        });

        return ((await response.json()) as { url: string }).url;
    });
    await page.context().clearCookies();

    return new URL(link).pathname + new URL(link).hash;
}

test('shows the sign-in of the artboard: passkey first, then name or address and password', async ({
    page,
}) => {
    await page.goto('/login');

    await expect(page.getByRole('heading', { name: 'Anmelden' })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Mit Passkey anmelden' }),
    ).toBeVisible();
    await expect(
        page.getByRole('textbox', { name: 'Benutzername oder E-Mail' }),
    ).toBeVisible();
    await expect(page.getByLabel('Passwort', { exact: true })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Anmelden', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Ich habe einen Einladungslink' }),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: 'EN' })).toBeVisible();
});

test('opens the password form on a phone with "Mit Benutzername anmelden"', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 640 });
    await page.goto('/login');

    await expect(
        page.getByRole('textbox', { name: 'Benutzername oder E-Mail' }),
    ).toBeHidden();
    await page
        .getByRole('button', { name: 'Mit Benutzername anmelden' })
        .click();
    await expect(
        page.getByRole('textbox', { name: 'Benutzername oder E-Mail' }),
    ).toBeVisible();
});

test('answers a wrong password with one message that names no account', async ({
    page,
}) => {
    await page.goto('/login');
    await page
        .getByRole('textbox', { name: 'Benutzername oder E-Mail' })
        .fill('nobody-e2e');
    await page.getByLabel('Passwort', { exact: true }).fill('not-the-password');
    await page.getByRole('button', { name: 'Anmelden', exact: true }).click();

    await expect(
        page.getByText('Anmeldung fehlgeschlagen. Prüfe Namen und Passwort.'),
    ).toBeVisible();
});

test('redeems an invitation with a new passkey and signs in with it afterwards', async ({
    page,
}) => {
    const link = await newInvitationLink(page);
    await virtualAuthenticator(page);
    const username = `e2e-key-${Date.now() % 100000}`;

    await page.goto(link);
    await expect(
        page.getByRole('progressbar', { name: 'Fortschritt' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Los geht’s' }).click();
    await page.getByRole('radio', { name: /Passkey/ }).click();
    await page.getByRole('textbox', { name: 'Benutzername' }).fill(username);
    await page.getByRole('button', { name: 'Passkey anlegen' }).click();

    // Signed in: the friend's home.
    await page.waitForURL(/\/(shared)?$/);
    await page.context().clearCookies();

    await page.goto('/login');
    await page.getByRole('button', { name: 'Mit Passkey anmelden' }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await expect(page).not.toHaveURL(/\/login/);
});
