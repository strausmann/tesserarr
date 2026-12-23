// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test as base } from '@playwright/test';
import type { Browser, BrowserContext } from '@playwright/test';

// Every spec imports `test` and `expect` from here, not from
// '@playwright/test' (e2e/security-headers.spec.ts checks that no spec does
// otherwise). The one change: a test fails when the browser reports a
// violation of the Content Security Policy on any page of any context it
// opened (ADR-0023). A page that loads or runs something its policy does not
// allow is a defect of the page, however well the test itself passes.
//
// Both signals are read: the `securitypolicyviolation` event inside the page
// (it names the directive and what was blocked) and the console message the
// browser writes for the same event (it also covers a frame or a worker that
// the init script cannot reach). A test that provokes a violation on purpose
// takes it with `policyViolations.take()` and says what it expects.
//
// The contexts are watched where they are made: the `context` fixture and
// `browser.newContext()` in a spec both go through the browser, which is
// wrapped once per worker.

const REPORT = '__tesserarrPolicyViolation';

/** Violations the browser reported since the last test ended, one line each. */
const seen: string[] = [];

/** One violation per line: what was refused, where, and which rule refused it. */
async function watch(context: BrowserContext): Promise<void> {
    await context.exposeBinding(REPORT, (_source, line: string) => {
        seen.push(line);
    });
    await context.addInitScript((binding) => {
        window.addEventListener('securitypolicyviolation', (event) => {
            const report = (
                window as unknown as Record<string, (line: string) => void>
            )[binding];
            report?.(
                `${event.effectiveDirective} refused ${event.blockedURI || 'an inline element'} on ${location.href} ` +
                    `(${event.sourceFile || 'the page'}:${event.lineNumber})`,
            );
        });
    }, REPORT);
    context.on('console', (message) => {
        if (/content[ -]security[ -]policy/i.test(message.text())) {
            seen.push(`console: ${message.text()}`);
        }
    });
}

export type PolicyViolations = {
    /** Returns the violations reported so far and forgets them: the test says it expected them. */
    take: () => string[];
    /** The violations so far, kept: for waiting until one has been reported. */
    peek: () => string[];
};

export const test = base.extend<
    { policyViolations: PolicyViolations },
    { browser: Browser }
>({
    browser: [
        async ({ browser }, use) => {
            const makeContext = browser.newContext.bind(browser);
            browser.newContext = async (options) => {
                const context = await makeContext(options);
                await watch(context);

                return context;
            };
            await use(browser);
        },
        { scope: 'worker' },
    ],

    policyViolations: [
        async ({ browser }, use) => {
            expect(browser.isConnected()).toBe(true);
            const violations: PolicyViolations = {
                take: () => seen.splice(0, seen.length),
                peek: () => [...seen],
            };
            await use(violations);
            // What is still here after the test body: nobody expected it.
            expect(
                violations.take(),
                'the browser reported a Content Security Policy violation',
            ).toEqual([]);
        },
        { auto: true },
    ],
});

export { expect };
export * from '@playwright/test';
