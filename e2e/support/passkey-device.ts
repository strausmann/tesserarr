// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { connect, createServer } from 'node:net';
import type { Server } from 'node:net';
import type { CDPSession, Page } from '@playwright/test';
import { test } from './test';

// What a passkey needs in the browser tests.
//
// WebAuthn needs a secure context. The e2e app runs on plain http under its container name, which Chromium does not
// treat as secure (and this headless build ignores --unsafely-treat-insecure-origin-as-secure). So a passkey test
// reaches the app through a forward on localhost, which is secure; the e2e environment names localhost as the
// passkeys' relying party (TESSERARR_PASSKEY_RP_ID, TESSERARR_PASSKEY_ORIGINS in scripts/e2e/run.sh).

export const local = 'http://localhost:8080';

/** Opens the forward for the tests of the calling file. */
export function useLocalhost(): void {
    const base = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080');
    let forward: Server | null = null;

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
}

export const AUTHENTICATOR = {
    protocol: 'ctap2',
    transport: 'internal',
    hasResidentKey: true,
    hasUserVerification: true,
    isUserVerified: true,
    automaticPresenceSimulation: true,
} as const;

/** A device that makes a passkey as soon as the page asks for one. */
export async function virtualAuthenticator(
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
