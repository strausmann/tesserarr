// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { Browser, Page } from '@playwright/test';
import {
    instance,
    newInvitation,
    newSubject,
    personAtPortal,
    pickPortal,
    removePortalAccounts,
    setHeaderSignIn,
} from './support/header-portal';

// Redeeming an invitation through the header portal in a real browser (#220),
// from the link of the invitation to the signed-in page. The portal is the
// test portal of e2e/header-auth/nginx.conf on :8083, which takes the person
// from a cookie; every test uses a subject of its own, so none leaves an
// account behind that another expects not to exist.
//
// Whom an invitation admits (ADR-0004, InvitationService): an access
// invitation admits whoever opens it first, a recovery invitation only the
// account it was issued for. What the portal says about a person never admits
// anybody without one.

test.use({ locale: 'de-DE' });

test.skip(pickPortal === '', 'no test portal (E2E_HEADER_PICK_URL is not set)');

const CONTINUE = 'Mit deiner Portal-Anmeldung weiter';
const NOT_REDEEMABLE = 'Dieser Einladungslink lässt sich nicht verwenden';
const LOGIN_FAILED = 'Die Anmeldung über dein Portal hat nicht geklappt';
const NO_ACCOUNT = 'Für diese Portal-Anmeldung gibt es noch kein Konto';

test.beforeAll(async ({ browser }) => {
    await setHeaderSignIn(browser, true);
});

test.afterAll(async ({ browser, playwright }) => {
    // The accounts of these persons gone first: the users page of the UI gate lists every account, and an account
    // whose only way in is the portal makes the switching off refuse (ADR-0022).
    const request = await playwright.request.newContext();
    try {
        await removePortalAccounts(request);
    } finally {
        await request.dispose();
    }
    // Switched off again: the other specs expect the sign-in page as it is.
    await setHeaderSignIn(browser, false);
});

/** Opens the link of an invitation at the portal and presses the portal button, as the invited person does. */
async function redeemAtPortal(page: Page, link: string): Promise<void> {
    await page.goto(`${pickPortal}${link}`);
    await page.getByRole('button', { name: CONTINUE }).click();
}

/** The account page opens (a guest would be sent to the sign-in) and carries the name the portal gave. */
async function expectSignedInAs(page: Page, subject: string): Promise<void> {
    await page.goto(`${pickPortal}/account`);
    await expect(page).toHaveURL(/\/account$/);
    await expect(page.getByText(`Portal ${subject}`).first()).toBeVisible();
}

async function expectSignedOut(page: Page): Promise<void> {
    await page.goto(`${pickPortal}/account`);
    await expect(page).toHaveURL(/\/login$/);
}

/** Gives a subject an account of its own, through an access invitation. */
async function giveAccount(
    browser: Browser,
    link: string,
    subject: string,
): Promise<void> {
    const context = await personAtPortal(browser, subject);
    try {
        const page = await context.newPage();
        await redeemAtPortal(page, link);
        await expect(page).toHaveURL(/\/shared$/);
    } finally {
        await context.close();
    }
}

test('redeems an invitation through the portal and is signed in, and the next visit needs no invitation', async ({
    browser,
    request,
}) => {
    const link = await newInvitation(request, 'access');
    const subject = newSubject();
    const context = await personAtPortal(browser, subject);
    const page = await context.newPage();

    // The hand-over: the token goes in the body of a POST, never in an address.
    await page.goto(`${pickPortal}${link}`);
    const handOver = page.waitForRequest(
        (r) =>
            r.method() === 'POST' &&
            r.url() === `${pickPortal}/auth/header/invitation`,
    );
    await page.getByRole('button', { name: CONTINUE }).click();
    const posted = await handOver;
    expect(posted.postData()).toContain(link.split('#')[1]);
    expect(posted.url()).not.toContain(link.split('#')[1]);

    // The entry made the account and the session; the browser ends on the home of the account, at the portal.
    await expect(page).toHaveURL(`${pickPortal}/shared`);
    await expectSignedInAs(page, subject);
    await context.close();

    // A second visit through the portal, in a browser without a session: the identity is known, no invitation.
    const again = await personAtPortal(browser, subject);
    const second = await again.newPage();
    await second.goto(`${pickPortal}/auth/header`);
    await expect(second).toHaveURL(`${pickPortal}/shared`);
    await expectSignedInAs(second, subject);
    await again.close();
});

test('refuses the same link a second time: used once, it is gone', async ({
    browser,
    request,
}) => {
    const link = await newInvitation(request, 'access');
    await giveAccount(browser, link, newSubject());

    const stranger = await personAtPortal(browser, newSubject());
    const page = await stranger.newPage();
    await page.goto(`${pickPortal}${link}`);

    await expect(page.getByRole('alert')).toContainText(NOT_REDEEMABLE);
    await expect(page.getByRole('button', { name: CONTINUE })).toHaveCount(0);
    await expectSignedOut(page);
    await stranger.close();
});

test('refuses a link that used up between opening the page and pressing the button', async ({
    browser,
    request,
}) => {
    const link = await newInvitation(request, 'access');
    const late = newSubject();
    const slow = await personAtPortal(browser, late);
    const page = await slow.newPage();
    // The page shows the invitation and the button ...
    await page.goto(`${pickPortal}${link}`);
    await expect(page.getByRole('button', { name: CONTINUE })).toBeVisible();

    // ... somebody else redeems it first ...
    await giveAccount(browser, link, newSubject());

    // ... and the press finds the invitation gone: said on the page, nobody signed in, no account made.
    await page.getByRole('button', { name: CONTINUE }).click();
    await expect(page.getByRole('alert')).toContainText(NOT_REDEEMABLE);
    await expectSignedOut(page);
    await page.goto(`${pickPortal}/auth/header`);
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toContainText(NO_ACCOUNT);
    await slow.close();
});

test('refuses an expired link: the page says so and offers no portal button', async ({
    browser,
    request,
}) => {
    const link = await newInvitation(request, 'expired');
    const context = await personAtPortal(browser, newSubject());
    const page = await context.newPage();
    await page.goto(`${pickPortal}${link}`);

    await expect(page.getByRole('alert')).toContainText(NOT_REDEEMABLE);
    await expect(page.getByRole('button', { name: CONTINUE })).toHaveCount(0);
    await expectSignedOut(page);
    await context.close();
});

test('does not take a recovery invitation from a person who has another account', async ({
    browser,
    request,
}) => {
    // The portal's person has an account of their own ...
    const subject = newSubject();
    await giveAccount(browser, await newInvitation(request, 'access'), subject);

    // ... and presents a recovery invitation of the account of somebody else.
    const recovery = await newInvitation(request, 'recovery');
    const context = await personAtPortal(browser, subject);
    const page = await context.newPage();
    await redeemAtPortal(page, recovery);

    await expect(page.getByRole('alert')).toContainText(NOT_REDEEMABLE);
    await expectSignedOut(page);

    // Refused, not used up: the link still opens the page of the recovery invitation for the account it names.
    const owner = await browser.newContext({ locale: 'de-DE' });
    const open = await owner.newPage();
    await open.goto(`${pickPortal}${recovery}`);
    await expect(open.getByText('e2e-friend').first()).toBeVisible();
    await expect(open.getByRole('button', { name: CONTINUE })).toBeVisible();
    await owner.close();
    await context.close();
});

test('does not honour a forged portal entry straight at the instance, and the invitation survives it', async ({
    browser,
    request,
}) => {
    const link = await newInvitation(request, 'access');
    const subject = newSubject();

    // Straight at the instance with the headers a portal would send, but not from the portal's address and
    // with a wrong secret. Two layers refuse this (the sender address first, then the secret), and either
    // is enough: this test turns red only when both are gone, so it proves the outcome (nobody is signed in,
    // nothing is made, the link is not used up) and not either layer. Each layer alone is pinned by the PHP
    // tests of the middleware (tests/Feature/Auth/HeaderLoginTest.php: sender, missing, empty and wrong secret).
    const forger = await browser.newContext({
        locale: 'de-DE',
        extraHTTPHeaders: {
            'X-Tesserarr-Header-Auth': 'not-the-secret',
            'Remote-User-Id': subject,
            'Remote-Name': `Portal ${subject}`,
            'X-Forwarded-For': '192.0.2.1',
        },
    });
    const page = await forger.newPage();
    await page.goto(`${instance}${link}`);
    await page.getByRole('button', { name: CONTINUE }).click();

    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toContainText(LOGIN_FAILED);
    await page.goto(`${instance}/account`);
    await expect(page).toHaveURL(/\/login$/);
    await forger.close();

    // Nothing was made and nothing used up: the real portal still redeems the same link.
    const person = await personAtPortal(browser, subject);
    const honest = await person.newPage();
    await redeemAtPortal(honest, link);
    await expect(honest).toHaveURL(`${pickPortal}/shared`);
    await person.close();
});
