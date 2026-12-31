// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { randomBytes } from 'node:crypto';
import { expect } from '@playwright/test';
import type {
    APIRequestContext,
    Browser,
    BrowserContext,
} from '@playwright/test';
import { signInAs } from './gate';

// What the header sign-in specs share: the switch of the method in the
// settings of an operator, an invitation from the e2e image, and a person at
// the test portal that takes its subject from a cookie (e2e/header-auth/nginx.conf,
// :8083).

/** The portal where the browser says who it is (E2E_HEADER_PICK_URL); empty when no portal runs. */
export const pickPortal = process.env.E2E_HEADER_PICK_URL ?? '';

/** The instance itself, straight, without the portal in front. */
export const instance = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080';

const SWITCH = /Anmeldung hinter einem Proxy erlauben/;
const SAVE = 'Kopfzeilen-Anmeldung speichern';

/** An operator switches the header sign-in on or off in the sign-in settings, as a person would. */
export async function setHeaderSignIn(
    browser: Browser,
    on: boolean,
): Promise<void> {
    const operator = await browser.newContext({ locale: 'de-DE' });
    try {
        const page = await operator.newPage();
        await signInAs(page, 'operator');
        await page.goto('/settings/sign-in');
        const toggle = page.getByRole('switch', { name: SWITCH });
        if (on) {
            await toggle.check();
            await page.getByRole('button', { name: SAVE }).click();
            await expect(
                page.getByText('Kopfzeilen-Anmeldung gespeichert.'),
            ).toBeVisible();
        } else {
            await toggle.uncheck();
            const saved = page.waitForResponse(
                (response) =>
                    response.url().endsWith('/settings/sign-in/header') &&
                    response.request().method() === 'PUT',
            );
            await page.getByRole('button', { name: SAVE }).click();
            // A refusal answers 422 (accounts that would be left without a way to sign in, ADR-0025): the method would
            // stay on and the next spec would start from a page that is not as it expects.
            expect(
                (await saved).status(),
                'switching the method off',
            ).toBeLessThan(400);
            // A refusal of the form comes back as a redirect too: only the message says it was saved.
            await expect(
                page.getByText('Kopfzeilen-Anmeldung gespeichert.'),
            ).toBeVisible();
        }
    } finally {
        await operator.close();
    }
}

export type InvitationKind = 'access' | 'expired' | 'recovery';

/** A new invitation from the e2e image (E2eInvitationController): the link as `/invite#<token>`. */
export async function newInvitation(
    request: APIRequestContext,
    kind: InvitationKind,
): Promise<string> {
    const response = await request.get(`/_testing/invitation/${kind}`);
    expect(response.status(), `a ${kind} invitation from the e2e image`).toBe(
        201,
    );
    const { path } = (await response.json()) as { path: string };
    expect(path).toMatch(/^\/invite#[A-Za-z0-9_-]{43}$/);

    return path;
}

/** A subject nobody has used: the portal makes it the person's identity. */
export function newSubject(): string {
    return `e2e-${randomBytes(5).toString('hex')}`;
}

/**
 * Removes the accounts the specs made through the portal (E2ePortalAccountsController):
 * left in place they would count against the tab stops of the users page in its UI gate.
 */
export async function removePortalAccounts(
    request: APIRequestContext,
): Promise<void> {
    const response = await request.get(
        `${instance}/_testing/portal-accounts/remove`,
    );
    expect(response.status()).toBe(200);
}

/** A browser of its own, signed in at the test portal as `subject` (no session at the instance yet). */
export async function personAtPortal(
    browser: Browser,
    subject: string,
): Promise<BrowserContext> {
    const context = await browser.newContext({ locale: 'de-DE' });
    await context.addCookies([
        { name: 'e2e_portal_subject', value: subject, url: pickPortal },
    ]);

    return context;
}
