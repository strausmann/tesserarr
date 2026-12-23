// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { Browser } from '@playwright/test';
import { serveFixtures } from './support/fixtures';
import { signInAs } from './support/gate';
import {
    expectFrameInSight,
    expectInSight,
    expectReachable,
    installVisualViewport,
    keyboardModes,
    openKeyboard,
    prepareKeyboard,
    resetKeyboard,
} from './support/keyboard';
import {
    PREFIX,
    createShare,
    keyboardCases,
    removeShares,
} from './support/keyboard-cases';
import type { KeyboardCase, Memo } from './support/keyboard-cases';
import { dialogInsetFindings } from './support/phone-rules';

// With the on-screen keyboard open, the focused field, its first option and
// the main buttons of a dialog stay in sight (CONTRIBUTING.md, "Web UI: the
// on-screen keyboard and inputs"). Every dialog, search and combobox of the
// interface has a case in e2e/support/keyboard-cases.ts (the guard is in
// e2e/source-guards.spec.ts); a case runs in every mode of keyboardModes, one
// after the other, with its data made once. A real device check on
// Android/Chrome and iPhone/Safari stays part of the release acceptance.

/** The time a case may take for all its modes. */
const CASE_TIMEOUT_MS = 180_000;

/** The time the data of a case may take to be made and to be taken away again. */
const DATA_TIMEOUT_MS = 180_000;

/** Runs `work` on a page of a fresh context, signed in as the role: the cleanup after a case that has no page left. */
async function inOwnContext(
    browser: Browser,
    baseURL: string | undefined,
    role: KeyboardCase['as'],
    work: (page: Awaited<ReturnType<Browser['newPage']>>) => Promise<void>,
): Promise<void> {
    const context = await browser.newContext({ baseURL });
    try {
        const page = await context.newPage();
        await signInAs(page, role);
        await work(page);
    } finally {
        await context.close();
    }
}

/** The time one action of one mode may take (sign-in, opening the page, a check): a hang is named long before the case. */
const STEP_TIMEOUT_MS = 30_000;

/**
 * One action of one mode, with a time limit of its own. A hang then ends with "mode X, step Y" in the message and not
 * with the whole time of the case used up on one missing element: this is an earlier and clearer message, not a longer
 * timeout.
 */
async function step<T>(
    mode: (typeof keyboardModes)[number],
    what: string,
    work: () => Promise<T>,
): Promise<T> {
    try {
        return await test.step(`${mode.name}: ${what}`, work, {
            timeout: STEP_TIMEOUT_MS,
        });
    } catch (error) {
        throw new Error(
            `mode "${mode.name}", step "${what}" failed or hangs (limit ${STEP_TIMEOUT_MS / 1000} s): ${(error as Error).message}`,
            { cause: error },
        );
    }
}

/** One case in one mode: the screen of the mode, the keyboard open, then everything the case promises in sight. */
async function check(
    page: Parameters<KeyboardCase['focus']>[0],
    kase: KeyboardCase,
    memo: Memo,
    mode: (typeof keyboardModes)[number],
): Promise<void> {
    // Leave the page of the mode before: its late requests (the catalogue asks for its level after the page has
    // loaded) would answer with the cookie of the session the sign-in below replaces, and the browser would keep
    // that one: the next page then redirects to the sign-in (trace of the red run 51417535037: GET /api/v1/app/
    // catalog/shares/1/level started 23 ms after the sign-in request and set the old session cookie again).
    await step(mode, 'leave the page of the mode before', () =>
        page.goto('about:blank'),
    );
    // A new sign-in per mode: the e2e account holds a fresh proof of its second factor for one use (the app set up
    // anew, the provider saved), and a mode must start as the only mode of its case did.
    await step(mode, 'sign in', () => signInAs(page, kase.as));
    await step(mode, `open ${kase.path}`, async () => {
        await page.goto(kase.path);
        await kase.open?.(page, memo);
    });
    await step(mode, 'size the screen', () => prepareKeyboard(page, mode));
    const seen = await step(mode, 'focus the field', () =>
        kase.focus(page, memo),
    );
    await step(mode, 'open the keyboard', () => openKeyboard(page, mode));

    await step(mode, 'the focused field is in sight', () =>
        seen.pan
            ? expectReachable(seen.field, 'the focused field', mode.kind)
            : expectInSight(seen.field, 'the focused field'),
    );
    if (seen.firstOption) {
        const option = seen.firstOption;
        await step(mode, 'the first option is in sight', () =>
            expectInSight(option, 'the first option'),
        );
    }
    for (const [i, button] of seen.buttons.entries()) {
        await step(mode, `main button ${i + 1} is in sight`, () =>
            expectInSight(button, `main button ${i + 1}`),
        );
    }
    for (const [i, control] of (seen.reachable ?? []).entries()) {
        await step(mode, `control ${i + 1} is reachable`, () =>
            expectReachable(control, `control ${i + 1}`, mode.kind),
        );
    }
    // The frame of a dialog as a whole: long names must not push it out of the screen.
    await step(mode, 'the dialog frame is in sight', async () => {
        const dialog = page.getByRole('dialog').filter({ visible: true });
        if ((await dialog.count()) === 1) {
            await expectFrameInSight(dialog, 'the dialog');
        }
    });
    // Space between the frame and what a dialog shows (issue #282): a dialog whose content touches its frame is cut.
    await step(mode, 'the dialog keeps space inside its frame', async () => {
        expect(
            await dialogInsetFindings(page),
            'every dialog keeps space between its frame and its content',
        ).toEqual([]);
    });
    await resetKeyboard(page);
}

/** Every mode of one case; a failing mode does not hide the others, and the message names its mode and step. */
async function runModes(
    page: Parameters<KeyboardCase['focus']>[0],
    kase: KeyboardCase,
    memo: Memo,
): Promise<void> {
    const failed: string[] = [];
    for (const mode of keyboardModes) {
        try {
            await check(page, kase, memo, mode);
        } catch (error) {
            failed.push(`${(error as Error).message} (page: ${page.url()})`);
        }
    }
    expect(failed, `${kase.name} fails in ${failed.length} mode(s)`).toEqual(
        [],
    );
}

test.describe('on-screen keyboard', () => {
    // The case that is running, for the cleanup after it. The cleanup does not run in the test itself: a test that
    // ran into its timeout has no page left, and the data it made would stay for every case and spec after it.
    let running: { kase: KeyboardCase; memo: Memo } | null = null;

    test.beforeEach(async ({ context, page }) => {
        await installVisualViewport(context);
        await serveFixtures(page);
    });

    test.afterEach(async ({ browser, baseURL }) => {
        const done = running;
        running = null;
        if (done?.kase.cleanup) {
            test.setTimeout(DATA_TIMEOUT_MS);
            await inOwnContext(browser, baseURL, done.kase.as, (page) =>
                done.kase.cleanup!(page, done.memo),
            );
        }
    });

    for (const kase of keyboardCases.filter((one) => one.needs === undefined)) {
        test(`${kase.name}: field, first option and main buttons are in sight`, async ({
            page,
        }) => {
            test.setTimeout(CASE_TIMEOUT_MS);
            const memo: Memo = {};
            running = { kase, memo };
            await signInAs(page, kase.as);
            await page.goto(kase.path);
            await kase.prepare?.(page, memo);
            await runModes(page, kase, memo);
        });
    }

    // The cases about media shares share two shares (the catalogue offers its list of shares only for two); they are
    // made once and taken away after the last case, in a context of their own, whatever the cases found.
    test.describe('with media shares', () => {
        const memo: Memo = {};

        test.beforeAll(async ({ browser, baseURL }) => {
            test.setTimeout(DATA_TIMEOUT_MS);
            memo.share =
                `${PREFIX} share ${Date.now().toString(36)} ${'Unbroken'.repeat(8)}`.slice(
                    0,
                    80,
                );
            memo.share2 = `${PREFIX} share two ${Date.now().toString(36)}`;
            await inOwnContext(browser, baseURL, 'operator', async (page) => {
                await createShare(page, memo.share!, 'a');
                await createShare(page, memo.share2!, 'b');
                // Both shares must be on offer before the first case runs: a case that needs them would otherwise
                // wait for its whole time for an element that is not there, with nothing to say why.
                await page.goto('/media-shares');
                for (const name of [memo.share!, memo.share2!]) {
                    await expect(
                        page.getByRole('row', { name: new RegExp(name) }),
                        `the shared media share "${name}" is not listed on /media-shares`,
                    ).toBeVisible({ timeout: 15_000 });
                }
            });
        });

        test.afterAll(async ({ browser, baseURL }) => {
            test.setTimeout(DATA_TIMEOUT_MS);
            await inOwnContext(browser, baseURL, 'operator', (page) =>
                removeShares(page),
            );
        });

        for (const kase of keyboardCases.filter(
            (one) => one.needs === 'shares',
        )) {
            test(`${kase.name}: field, first option and main buttons are in sight`, async ({
                page,
            }) => {
                test.setTimeout(CASE_TIMEOUT_MS);
                await signInAs(page, kase.as);
                await page.goto(kase.path);
                await runModes(page, kase, memo);
            });
        }
    });
});
