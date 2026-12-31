// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { assertArtboard } from './artboard';
import {
    PHONE_MAX_WIDTH,
    assertLayoutRules,
    assertPhoneRules,
    measurePhone,
} from './phone-rules';
import type { GatedView, Role, Theme } from './views';

export type Viewport = { width: number; height: number };

/** Signs the browser in as the fixture account of the role (E2eLoginController). */
export async function signInAs(page: Page, role: Role): Promise<void> {
    if (role === 'guest') {
        return;
    }
    const response = await page.goto(`/_testing/login/${role}`);
    expect(response?.ok(), `sign-in as ${role} through /_testing/login`).toBe(
        true,
    );
}

type FocusStop = { tag: string; name: string; ring: boolean; frame: boolean };

/**
 * The most tab stops a view may have in its own content. A view with more
 * stops than this is too dense to work through with a keyboard.
 *
 * Counted are the stops outside the app frame (`data-gate-frame`: the skip
 * link, the top bar and the sidebar of AppSidebarLayout). The frame is the
 * same on every page: counted per view, every new navigation entry would
 * push the densest view over the limit without that view changing at all
 * (task 10a, the entry "Mail & PGP"). The frame has its own limit,
 * FRAME_STOPS, checked once in e2e/app-shell.spec.ts. Every stop, frame or
 * not, still has to show a focus ring, and Tab has to come back to the start.
 */
export const FOCUS_STOPS = 30;

/** The most tab stops the app frame may have (e2e/app-shell.spec.ts). */
export const FRAME_STOPS = 20;

/** The most stops walked in all: a longer tab order is taken as a focus trap. */
const WALK_LIMIT = FOCUS_STOPS + FRAME_STOPS;

/**
 * Walks the tab order from the start of the page and reports each stop:
 * whether the focused element shows a ring, that is the browser's own ring
 * (`outline-style: auto`), an opaque outline of at least 2 px, or a
 * box-shadow that only the focused state has (the kit draws its rings with
 * box-shadow and also has a resting shadow). Walks until the focus leaves the
 * page or comes back to the first stop (`complete`), at most WALK_LIMIT.
 * Each stop says whether it belongs to the app frame (`data-gate-frame`).
 */
async function walkFocus(
    page: Page,
): Promise<{ tabbable: number; stops: FocusStop[]; complete: boolean }> {
    // A group of radio buttons is one tab stop (the checked one, or the
    // first while none is checked); the arrow keys move inside it (HTML). A
    // group is the name within its form (or outside any form).
    const tabbable = await page.evaluate(() => {
        const groups = new Map<HTMLFormElement | null, Set<string>>();

        return [
            ...document.querySelectorAll<HTMLElement>(
                'a[href], button, input, select, textarea, summary, [tabindex]',
            ),
        ].filter((el) => {
            if (
                el.tabIndex < 0 ||
                (el as HTMLButtonElement).disabled ||
                el.getClientRects().length === 0 ||
                el.closest('[inert]')
            ) {
                return false;
            }
            // What lies in a folded <details> (but not its summary) is not reachable until it is opened.
            for (
                let d = el.closest('details');
                d !== null;
                d = d.parentElement?.closest('details') ?? null
            ) {
                if (
                    !d.open &&
                    !el.closest('summary')?.parentElement?.isSameNode(d)
                ) {
                    return false;
                }
            }
            if (
                el instanceof HTMLInputElement &&
                el.type === 'radio' &&
                el.name !== ''
            ) {
                const names = groups.get(el.form) ?? new Set<string>();
                if (names.has(el.name)) {
                    return false;
                }
                names.add(el.name);
                groups.set(el.form, names);
            }

            return true;
        }).length;
    });
    await page.evaluate(() =>
        (document.activeElement as HTMLElement | null)?.blur(),
    );
    const stops: FocusStop[] = [];
    let first: string | null = null;
    let complete = false;
    for (let i = 0; i <= WALK_LIMIT; i++) {
        await page.keyboard.press('Tab');
        const stop = await page.evaluate(async () => {
            const el = document.activeElement as HTMLElement | null;
            if (!el || el === document.body) {
                return null;
            }
            el.dataset.gateStop ??= String(Math.random());
            const look = () => {
                const s = getComputedStyle(el);
                return {
                    outline: s.outlineStyle,
                    width: parseFloat(s.outlineWidth),
                    color: s.outlineColor,
                    shadow: s.boxShadow,
                };
            };
            // A ring that fades in (`transition-shadow`) is measured once its
            // transition has finished, not in its first frame.
            const settled = () =>
                Promise.all(
                    el
                        .getAnimations()
                        .map((a) => a.finished.catch(() => undefined)),
                );
            await settled();
            const focused = look();
            el.blur();
            await settled();
            const resting = look();
            // Back onto the element, so the next Tab continues from here.
            el.focus({
                preventScroll: true,
                focusVisible: true,
            } as FocusOptions);
            const transparent = (c: string) =>
                c === 'transparent' || /rgba\(.*,\s*0\)$/.test(c);
            // `auto` is the browser's own focus ring, drawn whatever the width says.
            const outlined =
                focused.outline === 'auto' ||
                (focused.outline !== 'none' &&
                    focused.width >= 2 &&
                    !transparent(focused.color));
            const shadowed =
                focused.shadow !== 'none' && focused.shadow !== resting.shadow;
            const name = (el.getAttribute('aria-label') ?? el.textContent ?? '')
                .trim()
                .slice(0, 40);

            return {
                id: el.dataset.gateStop,
                tag: el.tagName.toLowerCase(),
                name,
                ring: outlined || shadowed,
                frame: el.closest('[data-gate-frame]') !== null,
            };
        });
        if (!stop || stop.id === first) {
            complete = true;
            break;
        }
        if (stops.length === WALK_LIMIT) {
            break;
        }
        first ??= stop.id;
        stops.push({
            tag: stop.tag,
            name: stop.name,
            ring: stop.ring,
            frame: stop.frame,
        });
    }

    return { tabbable, stops, complete };
}

/** Resource types whose 4xx answer breaks the page; 4xx on fetch/XHR can be correct behaviour. */
const PAGE_RESOURCES = new Set([
    'document',
    'stylesheet',
    'script',
    'image',
    'font',
    'media',
]);

/**
 * The UI gate of ADR-0006 for one view, one viewport and one theme. Renders the
 * view and requires: every heading and control of the artboard, no horizontal
 * scrolling, a visible focus ring on every tab stop, at most FOCUS_STOPS of
 * them outside the app frame,
 * no serious or critical axe violation, no failed request (DNS, connection,
 * abort), no 5xx answer, no 4xx answer for the document or a stylesheet,
 * script, image, font or media file (4xx on fetch/XHR is allowed), and no
 * console error or uncaught exception. At the width of a phone (up to
 * PHONE_MAX_WIDTH) the phone rules of e2e/support/phone-rules.ts apply as well.
 * A screenshot is attached to the
 * report; it is not compared with anything.
 */
export async function assertUiGate(
    page: Page,
    view: Pick<GatedView, 'name' | 'path' | 'as' | 'expect' | 'prepare'>,
    viewport: Viewport,
    theme: Theme,
): Promise<void> {
    const consoleErrors: string[] = [];
    const failedRequests: string[] = [];
    const badAnswers: string[] = [];
    // The browser repeats every HTTP error answer as a console error. Those
    // answers are judged by `onResponse` below, so the repeat is not counted
    // twice; every other console error is.
    const httpStatusReport =
        /^Failed to load resource: the server responded with a status of \d{3}/;
    const onConsole = (msg: { type(): string; text(): string }) => {
        if (msg.type() === 'error' && !httpStatusReport.test(msg.text())) {
            consoleErrors.push(msg.text());
        }
    };
    const onPageError = (error: Error) =>
        consoleErrors.push(`uncaught: ${error.message}`);
    const onRequestFailed = (request: {
        url(): string;
        headers(): Record<string, string>;
        failure(): { errorText: string } | null;
    }) => {
        const error = request.failure()?.errorText ?? 'failed';
        // A partial reload of the page (something was announced) that the page
        // itself, or its leaving, gave up: nothing the view failed to load. The
        // prepare step of a view navigates away to seed data, which can do that.
        if (
            error === 'net::ERR_ABORTED' &&
            request.headers()['x-inertia-partial-data'] !== undefined
        ) {
            return;
        }
        failedRequests.push(`${request.url()} (${error})`);
    };
    const onResponse = (response: {
        status(): number;
        url(): string;
        request(): { resourceType(): string };
    }) => {
        const status = response.status();
        const type = response.request().resourceType();
        if (status >= 500 || (status >= 400 && PAGE_RESOURCES.has(type))) {
            badAnswers.push(`${status} ${type} ${response.url()}`);
        }
    };

    await page.setViewportSize(viewport);
    await page.emulateMedia({ colorScheme: theme });
    // Signing in is set-up, not the view under test: the gate listens only
    // once that page has been left. It may still start a request after it has
    // settled (a job finishes, the page reloads), which the next navigation
    // would abort and the view would be blamed for.
    await signInAs(page, view.as);
    await page.waitForLoadState('networkidle');
    await page.goto('about:blank');
    page.on('console', onConsole);
    page.on('pageerror', onPageError);
    page.on('requestfailed', onRequestFailed);
    page.on('response', onResponse);
    try {
        await page.goto(view.path, { waitUntil: 'networkidle' });

        const dark = await page.evaluate(() =>
            document.documentElement.classList.contains('dark'),
        );
        expect(dark, `the page renders in the ${theme} theme`).toBe(
            theme === 'dark',
        );

        // A view whose artboard shows a folded part open (the password form of
        // the sign-in on a phone) opens it first, as a person would.
        await view.prepare?.(page);
        await assertArtboard(page, view.expect);

        const scroll = await page.evaluate(() => ({
            content: document.documentElement.scrollWidth,
            viewport: document.documentElement.clientWidth,
        }));
        // The boxes that reach out are named: a number alone sends the next person looking for them.
        const reaching =
            scroll.content > scroll.viewport
                ? (await measurePhone(page)).page.slice(1).join('; ')
                : '';
        expect(
            scroll.content,
            `no horizontal scrolling: content ${scroll.content}px wide in a ${scroll.viewport}px viewport${reaching ? ` (${reaching})` : ''}`,
        ).toBeLessThanOrEqual(scroll.viewport);

        const focus = await walkFocus(page);
        expect(
            focus.complete,
            `Tab comes back to the start within ${WALK_LIMIT} stops (walked ${focus.stops.length}; more stops or a focus trap)`,
        ).toBe(true);
        const own = focus.stops.filter((s) => !s.frame).length;
        expect(
            own,
            `at most ${FOCUS_STOPS} tab stops in the content of the view, outside the app frame (has ${own})`,
        ).toBeLessThanOrEqual(FOCUS_STOPS);
        expect(
            focus.stops.length,
            `Tab reaches each of the ${focus.tabbable} tabbable elements`,
        ).toBeGreaterThanOrEqual(focus.tabbable);
        expect(
            focus.tabbable,
            'the page has a tabbable element',
        ).toBeGreaterThan(0);
        const ringless = focus.stops
            .filter((s) => !s.ring)
            .map((s) => `${s.tag} "${s.name}"`);
        expect(ringless, 'every tab stop shows a focus ring').toEqual([]);

        const axe = await new AxeBuilder({ page }).analyze();
        const severe = axe.violations
            .filter((v) => v.impact === 'serious' || v.impact === 'critical')
            .map((v) => `${v.impact}: ${v.id} (${v.nodes.length}×) ${v.help}`);
        expect(
            severe,
            'no serious or critical accessibility violation',
        ).toEqual([]);

        // Answers and requests first: the browser also logs them as console
        // errors, and they name the cause. An error answer first, because the
        // browser may then also abort the request (a 404 page is no stylesheet).
        expect(
            badAnswers,
            'no 5xx answer and no 4xx answer for a page resource',
        ).toEqual([]);
        expect(failedRequests, 'no failed request').toEqual([]);
        expect(consoleErrors, 'no console error').toEqual([]);

        // At the width of a phone, with touch emulation: nothing scrolls sideways, no word breaks in the middle,
        // inputs of 16 px, targets of 44 px, no raw translation key (issue #282).
        // The layout rules (no sideways scrolling, no crushed or cut-off text, no broken word, no raw key) hold at
        // every width.
        if (viewport.width <= PHONE_MAX_WIDTH) {
            await assertPhoneRules(page);
        } else {
            await assertLayoutRules(page);
        }
    } finally {
        page.off('console', onConsole);
        page.off('pageerror', onPageError);
        page.off('requestfailed', onRequestFailed);
        page.off('response', onResponse);
        await test
            .info()
            .attach(
                `${view.name} ${viewport.width}x${viewport.height} ${theme}`,
                {
                    body: await page.screenshot({ fullPage: true }),
                    contentType: 'image/png',
                },
            );
    }
}

/**
 * The app frame (`data-gate-frame`) of the page as it is: at most FRAME_STOPS
 * tab stops, each with a focus ring. Checked once (e2e/app-shell.spec.ts)
 * instead of in every view, because the frame is the same on every page.
 */
export async function assertFrameStops(page: Page): Promise<number> {
    const focus = await walkFocus(page);
    expect(
        focus.complete,
        `Tab comes back to the start within ${WALK_LIMIT} stops (walked ${focus.stops.length}; more stops or a focus trap)`,
    ).toBe(true);
    const frame = focus.stops.filter((s) => s.frame);
    expect(
        frame.length,
        `at most ${FRAME_STOPS} tab stops in the app frame (has ${frame.length})`,
    ).toBeLessThanOrEqual(FRAME_STOPS);
    expect(
        frame.filter((s) => !s.ring).map((s) => `${s.tag} "${s.name}"`),
        'every tab stop of the frame shows a focus ring',
    ).toEqual([]);

    return frame.length;
}
