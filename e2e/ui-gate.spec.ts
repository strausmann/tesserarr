// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import {
    assertArtboard,
    assertArtboardStates,
    stateFixtures,
} from './support/artboard';
import { serveFixtures } from './support/fixtures';
import type { Page } from '@playwright/test';
import { assertUiGate, signInAs } from './support/gate';
import { dialogInsetFindings, measurePhone } from './support/phone-rules';
import { gatedViews, themes, viewportsFor } from './support/views';
import type { GatedView } from './support/views';

// The UI gate (ADR-0006): every view of gatedViews at every viewport in both
// themes, plus the states of its artboard. The self-tests first: they show
// that the gate fails for the reason it names, on pages built to fail.

// The tests of this file do not depend on one another: CI cuts the suite into shards (`--shard`) and lets the shards
// split this file, which is the largest one.
test.describe.configure({ mode: 'parallel' });

const fixtureView = (
    file: string,
): Pick<GatedView, 'name' | 'path' | 'as' | 'expect'> => ({
    name: file,
    path: `/_fixtures/${file}`,
    as: 'guest',
    expect: {
        headings: ['Gate fixture'],
        controls: ['button:Continue'],
        states: [],
    },
});

const phone = { width: 360, height: 800 };

test.describe('the gate itself', () => {
    // The self-tests run at the width of a phone, so in a browser with touch emulation like a phone's.
    test.use({ hasTouch: true, isMobile: true });
    test.beforeEach(async ({ page }) => serveFixtures(page));

    test('passes on a page without defects', async ({ page }) => {
        await assertUiGate(page, fixtureView('clean.html'), phone, 'light');
    });

    // The start page after sign-in can still start a request (a queued job finishes and the page reloads). It is not
    // the view under test: what the navigation to the view aborts there is not counted.
    test('does not count a request of the page that signing in led to', async ({
        page,
    }) => {
        await page.route('**/_testing/login/operator', (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: "<script>setTimeout(() => fetch('/_fixtures/still-open'), 800)</script>",
            }),
        );
        // Never answered, so it is in flight when the view's page arrives.
        await page.route('**/_fixtures/still-open', () => {});
        await page.route('**/_fixtures/clean.html', async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 1500));
            await route.fallback();
        });

        await assertUiGate(
            page,
            { ...fixtureView('clean.html'), as: 'operator' },
            phone,
            'light',
        );
    });

    // A live channel can announce a change while a view is prepared; a partial reload the page gives up again is
    // nothing the view failed to load. A partial reload that fails to connect still counts.
    const partialReload = (give: 'up' | 'fail') => async (page: Page) => {
        await page.route('**/_fixtures/partial', async (route) => {
            if (give === 'fail') {
                await route.abort('connectionrefused');
            }
        });
        await page.evaluate(async (abandon) => {
            const controller = new AbortController();
            const reload = fetch('/_fixtures/partial', {
                headers: { 'X-Inertia-Partial-Data': 'rows' },
                signal: controller.signal,
            }).catch(() => undefined);
            if (abandon) {
                setTimeout(() => controller.abort(), 200);
            }
            await reload;
        }, give === 'up');
    };

    test('does not count a partial reload the page gave up', async ({
        page,
    }) => {
        await assertUiGate(
            page,
            { ...fixtureView('clean.html'), prepare: partialReload('up') },
            phone,
            'light',
        );
    });

    test('counts a partial reload that could not connect', async ({ page }) => {
        await expect(
            assertUiGate(
                page,
                {
                    ...fixtureView('clean.html'),
                    prepare: partialReload('fail'),
                },
                phone,
                'light',
            ),
        ).rejects.toThrow(/no failed request/);
    });

    // The app frame is checked once (e2e/app-shell.spec.ts), not per view.
    test('passes 30 stops of content beside a full app frame of 20', async ({
        page,
    }) => {
        await assertUiGate(
            page,
            fixtureView('frame-full.html'),
            phone,
            'light',
        );
    });

    test('fails on a horizontally scrolling page', async ({ page }) => {
        await expect(
            assertUiGate(page, fixtureView('overflow.html'), phone, 'light'),
        ).rejects.toThrow(
            /no horizontal scrolling: content 20\d\dpx wide in a 360px viewport/,
        );
    });

    // One defect per fixture; each test names the rule that must catch it.
    const broken: Array<[string, string, RegExp]> = [
        [
            'logs a console error',
            'console-error.html',
            /no console error[\s\S]*broken fixture/,
        ],
        [
            'has a tab stop without a focus ring',
            'no-focus-ring.html',
            /every tab stop shows a focus ring[\s\S]*button \\?"Continue/,
        ],
        [
            'has a serious or critical axe violation',
            'axe-violation.html',
            /no serious or critical accessibility violation[\s\S]*critical: button-name/,
        ],
        [
            'loads from a host that does not resolve',
            'failed-request.html',
            /no failed request[\s\S]*unreachable\.invalid\/pixel\.png \(net::ERR_NAME_NOT_RESOLVED\)/,
        ],
        [
            'has a sixth tab stop without a focus ring',
            'late-no-ring.html',
            /every tab stop shows a focus ring[\s\S]*Sixth/,
        ],
        [
            'has 31 tab stops in its own content',
            'too-many-stops.html',
            /at most 30 tab stops in the content of the view, outside the app frame \(has 31\)/,
        ],
        [
            'loads an image that answers 404',
            'missing-image.html',
            /no 5xx answer and no 4xx answer for a page resource[\s\S]*404 image \S*\/_fixtures\/missing\.png/,
        ],
        [
            'gets a 500 answer to a fetch',
            'server-error.html',
            /no 5xx answer and no 4xx answer for a page resource[\s\S]*500 fetch \S*\/_fixtures\/server-error/,
        ],
        [
            'loads a stylesheet that answers 404',
            'missing-stylesheet.html',
            /no 5xx answer and no 4xx answer for a page resource[\s\S]*404 stylesheet \S*\/_fixtures\/missing\.css/,
        ],
    ];
    for (const [defect, file, reason] of broken) {
        test(`fails on a page that ${defect}`, async ({ page }) => {
            await expect(
                assertUiGate(page, fixtureView(file), phone, 'light'),
            ).rejects.toThrow(reason);
        });
    }

    test('names the box that pushes the page wider than the window', async ({
        page,
    }) => {
        await expect(
            assertUiGate(
                page,
                fixtureView('phone-select-overflow.html'),
                phone,
                'light',
            ),
        ).rejects.toThrow(
            /no horizontal scrolling: content \d+px wide in a 360px viewport \(select "(All )?Bartholomew/,
        );
    });

    // The layout rules hold at every width, not only on a phone: one page per rule, at the width of a desktop.
    const layoutBroken: Array<[string, string, RegExp]> = [
        [
            'squeezes a text into a column of 44 px',
            'phone-crushed.html',
            /no text is squeezed into a column of a few characters[\s\S]*is squeezed into \d+ lines of about \d characters \(a column of 4\dpx\)/,
        ],
        [
            'squeezes a text into a column of 72 px',
            'phone-crushed-wide.html',
            /no text is squeezed into a column of a few characters[\s\S]*is squeezed into \d+ lines of about \d+ characters \(a column of 7\dpx\)/,
        ],
        [
            'has a box that cuts its text off',
            'phone-clipped.html',
            /no box cuts off the text it holds[\s\S]*cuts off \d+px of its content/,
        ],
        [
            'has boxes that cut their text off at the bottom',
            'phone-clipped-height.html',
            /no box cuts off the text it holds[\s\S]*cuts off \d+px of its content at the bottom[\s\S]*cuts off \d+px of its content at the bottom[\s\S]*is cut to a shape \(clip-path\)/,
        ],
        [
            'shows a key that is in no translation file',
            'phone-missing-key.html',
            /no raw translation key is shown[\s\S]*users\.never_written_text/,
        ],
        [
            'shows keys of a namespace nobody knows, in the title and in plain code',
            'phone-missing-key-title.html',
            /no raw translation key is shown[\s\S]*other\.never_written_text[\s\S]*newfeature\.page_title \(document title\)/,
        ],
    ];
    for (const [defect, file, reason] of layoutBroken) {
        test(`fails on a page that ${defect}, on a phone`, async ({ page }) => {
            await expect(
                assertUiGate(page, fixtureView(file), phone, 'light'),
            ).rejects.toThrow(reason);
        });
        test(`fails on a page that ${defect}, on a desktop`, async ({
            browser,
            baseURL,
        }) => {
            const context = await browser.newContext({
                baseURL,
                hasTouch: false,
                isMobile: false,
            });
            const desktopPage = await context.newPage();
            await serveFixtures(desktopPage);
            try {
                await expect(
                    assertUiGate(
                        desktopPage,
                        fixtureView(file),
                        { width: 1280, height: 900 },
                        'light',
                    ),
                ).rejects.toThrow(reason);
            } finally {
                await context.close();
            }
        });
    }

    // The phone rules (issue #282): one page per rule that breaks only that rule.
    const phoneBroken: Array<[string, string, RegExp]> = [
        [
            'has a table that scrolls sideways inside the page',
            'phone-inner-scroll.html',
            /no table or list scrolls sideways inside the page[\s\S]*scrolls sideways/,
        ],
        [
            'breaks a word in the middle although it fits',
            'phone-word-break.html',
            /no word is broken in the middle when it would fit on a line[\s\S]*is broken over 2 lines/,
        ],
        [
            'has an input with a font of 14 px',
            'phone-small-input.html',
            /every input, select and text area has a font of 16 px or more[\s\S]*font of 14px/,
        ],
        [
            'has a link of 30 px that stands on its own',
            'phone-small-target.html',
            /every touch target is 44 px each way[\s\S]*a \\?"Details\\?" is \d+x30px/,
        ],
        [
            'shows a translation key instead of its text',
            'phone-raw-key.html',
            /no raw translation key is shown[\s\S]*users\.lock/,
        ],
    ];
    for (const [defect, file, reason] of phoneBroken) {
        test(`fails on a page that ${defect}`, async ({ page }) => {
            await expect(
                assertUiGate(page, fixtureView(file), phone, 'light'),
            ).rejects.toThrow(reason);
        });
    }

    test('takes the two host names of Plex for text, and nothing else of that shape', async ({
        page,
    }) => {
        await page.goto(fixtureView('phone-plex-hosts.html').path);

        expect((await measurePhone(page)).keys).toEqual(['login.plex.tv']);
    });

    test('passes the name of a row beside a chevron of 44 px for the same place', async ({
        page,
    }) => {
        await assertUiGate(
            page,
            fixtureView('phone-row-link.html'),
            phone,
            'light',
        );
    });

    test('passes a small link inside running text: it is as big as its words', async ({
        page,
    }) => {
        await assertUiGate(
            page,
            fixtureView('phone-running-link.html'),
            phone,
            'light',
        );
    });

    test('fails the phone rules in a browser without touch emulation', async ({
        browser,
        baseURL,
    }) => {
        // A context made by hand takes the options of the group (touch) unless it says otherwise.
        const context = await browser.newContext({
            baseURL,
            hasTouch: false,
            isMobile: false,
        });
        const page = await context.newPage();
        await serveFixtures(page);
        try {
            await expect(
                assertUiGate(page, fixtureView('clean.html'), phone, 'light'),
            ).rejects.toThrow(
                /the phone rules run in a browser with touch emulation/,
            );
        } finally {
            await context.close();
        }
    });

    test('does not apply the phone rules at the width of a desktop', async ({
        page,
    }) => {
        await assertUiGate(
            page,
            fixtureView('phone-small-input.html'),
            { width: 1440, height: 900 },
            'light',
        );
    });

    test('the dialog rule finds a dialog whose content touches its frame, and only that one', async ({
        page,
    }) => {
        await page.setViewportSize(phone);
        await page.goto('/_fixtures/phone-dialog-flush.html');
        const findings = await dialogInsetFindings(page);

        expect(findings.length).toBeGreaterThan(0);
        expect(findings.every((f) => f.includes('of Flush'))).toBe(true);
        expect(findings.join('\n')).toMatch(/h2 "Remove the share\?"/);
    });

    test('fails when a state of the view loses an artboard control', async ({
        page,
    }) => {
        const view = {
            ...fixtureView('state-breaks-artboard.html'),
            expect: {
                headings: ['Gate fixture'],
                controls: ['button:Continue'],
                states: ['filled' as const],
            },
        };
        stateFixtures[view.name] = {
            filled: async (p) => {
                await p.getByRole('button', { name: 'Continue' }).click();
                await expect(p.getByText('Done')).toBeVisible();
            },
        };

        await expect(assertArtboardStates(page, view)).rejects.toThrow(
            /artboard control "button:Continue" is shown/,
        );
    });

    // inState: what only one state shows is checked in that state.
    const stateView = (inState: GatedView['inState']) => ({
        ...fixtureView('state-breaks-artboard.html'),
        expect: {
            headings: ['Gate fixture'],
            controls: [],
            states: ['filled' as const],
        },
        inState,
    });
    const fillState = (name: string) => {
        stateFixtures[name] = {
            filled: async (p) => {
                await p.getByRole('button', { name: 'Continue' }).click();
                await expect(p.getByText('Done')).toBeVisible();
            },
        };
    };

    test('passes when a state shows what inState lists for it', async ({
        page,
    }) => {
        const view = stateView({ filled: { texts: ['Done'] } });
        fillState(view.name);

        await assertArtboardStates(page, view);
    });

    test('fails when a state misses a control of its inState', async ({
        page,
    }) => {
        const view = stateView({ filled: { controls: ['button:Continue'] } });
        fillState(view.name);

        await expect(assertArtboardStates(page, view)).rejects.toThrow(
            /state "filled" shows the control "button:Continue"/,
        );
    });

    test('fails when a state misses a text of its inState', async ({
        page,
    }) => {
        const view = stateView({ filled: { texts: ['Saved'] } });
        fillState(view.name);

        await expect(assertArtboardStates(page, view)).rejects.toThrow(
            /state "filled" shows the text "Saved"/,
        );
    });

    test('fails when inState names a state the view never enters', async ({
        page,
    }) => {
        const view = stateView({ error: { texts: ['Done'] } });
        fillState(view.name);

        await expect(assertArtboardStates(page, view)).rejects.toThrow(
            /lists only its own states in inState/,
        );
    });

    test('fails when an artboard control is missing', async ({ page }) => {
        const login = gatedViews.find((v) => v.name === 'Login')!;
        // The expectation holds the German labels of the artboard.
        await page.goto(`${login.path}?lang=de`);

        await expect(
            assertArtboard(page, {
                ...login.expect,
                controls: [...login.expect.controls, 'button:Sign up'],
            }),
        ).rejects.toThrow(/artboard control "button:Sign up" is shown/);
    });
});

for (const view of gatedViews) {
    test.describe(`${view.name} (${view.artboard})`, () => {
        test.use({
            locale: view.locale ?? 'en-US',
            // The phone artboards are 390 × 844 on a touch screen.
            ...(view.viewport === 'phone'
                ? {
                      hasTouch: true,
                      isMobile: true,
                      viewport: { width: 390, height: 844 },
                  }
                : {}),
        });

        test('shows each state of its artboard', async ({ page }) => {
            await signInAs(page, view.as);
            await assertArtboardStates(page, view);
        });

        // A phone is a touch screen: its viewports run in a context with touch emulation (a mobile browser),
        // the others in a plain one. Playwright sets this per context, so each kind has its own group.
        for (const touch of [true, false]) {
            test.describe(touch ? 'phone, touch' : 'tablet and desktop', () => {
                test.use({ hasTouch: touch, isMobile: touch });

                for (const viewport of viewportsFor(view).filter(
                    (v) => v.touch === touch,
                )) {
                    for (const theme of themes) {
                        test(`passes the gate at ${viewport.name}, ${theme}`, async ({
                            page,
                        }) => {
                            await assertUiGate(page, view, viewport, theme);
                        });
                    }
                }
            });
        }
    });
}
