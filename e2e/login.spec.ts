// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { connect, createServer } from 'node:net';
import type { Server } from 'node:net';
import { expect, test } from './support/test';
import type { CDPSession, Page } from '@playwright/test';
import { signInAs } from './support/gate';
import {
    newSubject,
    personAtPortal,
    pickPortal,
    setHeaderSignIn,
} from './support/header-portal';

// Sign-in with a passkey end to end (task 11): an invitation is redeemed with
// a new passkey of Chromium's virtual authenticator (user verification on),
// then the account signs in with it on the sign-in page.
//
// WebAuthn needs a secure context. The e2e app runs on plain http under its
// container name, which Chromium does not treat as secure (and this headless
// build ignores --unsafely-treat-insecure-origin-as-secure). So the passkey
// test reaches the app through a forward on localhost, which is secure; the
// e2e environment names localhost as the passkeys' relying party
// (TESSERARR_PASSKEY_RP_ID, TESSERARR_PASSKEY_ORIGINS in scripts/e2e/run.sh).
const base = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080');
const local = 'http://localhost:8080';
let forward: Server | null = null;

test.use({ locale: 'de-DE' });

test.beforeAll(async () => {
    forward = createServer((client) => {
        const upstream = connect(Number(base.port || 80), base.hostname);
        client.pipe(upstream).pipe(client);
        upstream.on('error', () => client.destroy());
        client.on('error', () => upstream.destroy());
    });
    await new Promise<void>((resolve) =>
        forward?.listen(8080, '127.0.0.1', resolve),
    );
});

test.afterAll(async () => {
    await new Promise<void>((resolve) =>
        forward ? forward.close(() => resolve()) : resolve(),
    );
});

const AUTHENTICATOR = {
    protocol: 'ctap2',
    transport: 'internal',
    hasResidentKey: true,
    hasUserVerification: true,
    isUserVerified: true,
    automaticPresenceSimulation: true,
} as const;

async function virtualAuthenticator(
    page: Page,
): Promise<{ cdp: CDPSession; authenticatorId: string }> {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send(
        'WebAuthn.addVirtualAuthenticator',
        { options: AUTHENTICATOR },
    );

    return { cdp, authenticatorId };
}

/** A link to redeem: for a new account, or a recovery of the account `user`. */
async function newInvitationLink(page: Page, user?: number): Promise<string> {
    await signInAs(page, 'operator');
    const link = await page.evaluate(async (forUser) => {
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
            body: JSON.stringify({ days: 1, user: forUser }),
        });

        return ((await response.json()) as { url: string }).url;
    }, user);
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
    await expect(
        page.getByRole('link', { name: 'EN', exact: true }),
    ).toBeVisible();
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

    await page.goto(local + link);
    await expect(
        page.getByRole('progressbar', { name: 'Fortschritt' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Los geht’s' }).click();
    await page.getByRole('radio', { name: /^Passkey/ }).click();
    await page.getByRole('textbox', { name: 'Benutzername' }).fill(username);
    await page.getByRole('button', { name: 'Passkey anlegen' }).click();

    // Signed in, and the passkey is a second factor: its recovery codes come first.
    await page.waitForURL('**/account/recovery-codes');
    await expect(
        page
            .getByRole('list', { name: 'Deine neuen Wiederherstellungscodes' })
            .locator('code'),
    ).toHaveCount(10);
    await page.context().clearCookies();

    await page.goto(`${local}/login`);
    await page.getByRole('button', { name: 'Mit Passkey anmelden' }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await expect(page).not.toHaveURL(/\/login/);
});

test('asks an ordinary account for its own passkey, and recovers it by passkey, password or portal', async ({
    page,
    browser,
}) => {
    test.setTimeout(200_000);
    const link = await newInvitationLink(page);
    const { cdp, authenticatorId } = await virtualAuthenticator(page);
    const username = `e2e-own-${Date.now() % 100000}`;
    const password = `A long passphrase 7 for ${username}!`;

    await page.goto(local + link);
    await page.getByRole('button', { name: 'Los geht’s' }).click();
    await page
        .getByRole('radio', { name: /^Benutzername und Passwort/ })
        .click();
    await page.getByRole('textbox', { name: 'Benutzername' }).fill(username);
    await page.getByLabel('Passwort', { exact: true }).fill(password);
    await page.getByLabel('Passwort wiederholen').fill(password);
    await page.getByRole('button', { name: 'Konto anlegen' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/invite'));

    // Another browser is signed in already and has something typed, before the account has a factor.
    const elsewhere = await browser.newContext();
    const other = await elsewhere.newPage();
    await other.goto(`${local}/login`);
    await other
        .getByRole('textbox', { name: 'Benutzername oder E-Mail' })
        .fill(username);
    await other.getByLabel('Passwort', { exact: true }).fill(password);
    await other.getByRole('button', { name: 'Anmelden', exact: true }).click();
    await other.waitForURL((url) => url.pathname !== '/login');
    await other.goto(`${local}/account`);
    const key = other.getByLabel('Öffentlicher Schlüssel (optional)');
    const typed =
        '-----BEGIN PGP PUBLIC KEY BLOCK-----\nnot finished yet\n-----END PGP PUBLIC KEY BLOCK-----';
    await key.fill(typed);

    // A factor set up by choice: nothing makes one mandatory for this account.
    await page.goto(`${local}/account`);
    await page.getByRole('button', { name: 'Passkey hinzufügen' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Passwort', { exact: true }).fill(password);
    await dialog
        .getByRole('button', { name: 'Mit Passwort bestätigen' })
        .click();
    await page.waitForURL('**/account/recovery-codes');
    const recoveryCode = await page
        .getByRole('list', { name: 'Deine neuen Wiederherstellungscodes' })
        .locator('code')
        .first()
        .innerText();
    await page.context().clearCookies();

    // The open page in the other browser is not left by itself: a dialog, the text stays, and "Weiter"
    // leads to the factor and back to this page.
    await other.getByRole('button', { name: 'Schlüssel speichern' }).click();
    const door = other.getByRole('dialog', { name: 'Zweiter Faktor nötig' });
    await expect(door).toBeVisible();
    await expect(key).toHaveValue(typed);
    expect(new URL(other.url()).pathname).toBe('/account');
    await door.getByRole('button', { name: 'Weiter' }).click();
    await other.waitForURL('**/mfa/challenge');
    await other
        .getByRole('button', { name: 'Wiederherstellungscode verwenden' })
        .click();
    await other.getByLabel('Wiederherstellungscode').fill(recoveryCode);
    await other.getByRole('button', { name: 'Weiter', exact: true }).click();
    await other.waitForURL('**/account');
    await elsewhere.close();

    await page.goto(`${local}/login`);
    await page
        .getByRole('textbox', { name: 'Benutzername oder E-Mail' })
        .fill(username);
    await page.getByLabel('Passwort', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Anmelden', exact: true }).click();

    await page.waitForURL('**/mfa/challenge');
    await expect(
        page.getByRole('heading', { name: 'Zweiter Faktor' }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Mit Passkey bestätigen' }).click();
    await page.waitForURL((url) => url.pathname !== '/mfa/challenge');
    await page.goto(`${local}/account`);
    await expect(
        page.getByRole('heading', { name: 'Mein Konto' }),
    ).toBeVisible();

    const id = await page.evaluate(async () => {
        const response = await fetch('/api/v1/app/me', {
            headers: { 'X-Requested-With': 'tesserarr' },
        });

        return ((await response.json()) as { id: number }).id;
    });
    await page.context().clearCookies();
    // The redemption routes are limited per minute and address: let the window of the steps above run out.
    await page.waitForTimeout(61_000);

    // Recovery with a password: the account still has its passkey, so it is told first and has to tick.
    const byPassword = await newInvitationLink(page, id);
    await page.goto(local + byPassword);
    await page.getByRole('button', { name: 'Los geht’s' }).click();
    await page
        .getByRole('radio', { name: /^Benutzername und Passwort/ })
        .click();
    await page.getByLabel('Passwort', { exact: true }).fill(password);
    await page.getByLabel('Passwort wiederholen').fill(password);
    const create = page.getByRole('button', {
        name: 'Zugang wiederherstellen',
    });
    await expect(create).toBeDisabled();
    await page
        .getByRole('checkbox', {
            name: 'Verstanden, ich werde danach gefragt.',
        })
        .check();
    await create.click();
    await page.waitForURL('**/mfa/challenge');
    await page.context().clearCookies();

    // Recovery with a new passkey, the old one gone: in without any further question.
    const byPasskey = await newInvitationLink(page, id);
    await cdp.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId });
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: AUTHENTICATOR,
    });
    await page.goto(local + byPasskey);
    await page.getByRole('button', { name: 'Los geht’s' }).click();
    await page.getByRole('button', { name: 'Passkey anlegen' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/invite'));
    await page.goto(`${local}/account`);
    await expect(
        page.getByRole('heading', { name: 'Mein Konto' }),
    ).toBeVisible();

    // Recovery through the portal, which does not prove the factor: the same tick, then the factor.
    if (pickPortal === '') {
        return;
    }
    await page.context().clearCookies();
    const throughPortal = await newInvitationLink(page, id);
    await setHeaderSignIn(browser, true);
    const person = await personAtPortal(browser, newSubject());
    try {
        const portal = await person.newPage();
        await portal.goto(`${pickPortal}${throughPortal}`);
        const go = portal.getByRole('button', {
            name: 'Mit deiner Portal-Anmeldung weiter',
        });
        await expect(go).toBeDisabled();
        await portal
            .getByRole('checkbox', {
                name: 'Verstanden, ich werde danach gefragt.',
            })
            .check();
        await go.click();
        await portal.waitForURL('**/mfa/challenge');
    } finally {
        await person.close();
        await setHeaderSignIn(browser, false);
    }
});
