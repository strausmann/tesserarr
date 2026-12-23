// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect } from '@playwright/test';
import type { BrowserContext, Locator, Page } from '@playwright/test';

// The on-screen keyboard makes room in one of two ways (CONTRIBUTING.md, "Web
// UI: the on-screen keyboard and inputs"), so every case runs in both:
//   - resized: the layout viewport itself gets short (Chromium with
//     `interactive-widget=resizes-content`);
//   - covered: the layout viewport keeps its size and only
//     `window.visualViewport` shrinks (iOS Safari). Headless browsers cannot
//     do that, so `installVisualViewport` puts a stand-in in its place that a
//     test shrinks like a keyboard would: same properties, same events.
// After Labelyard e2e/short-viewport.spec.ts.

export type KeyboardMode = {
    name: string;
    kind: 'resized' | 'covered';
    width: number;
    height: number;
    /** Covered only: the height left above the keyboard. */
    visible?: number;
};

export const keyboardModes: KeyboardMode[] = [
    {
        name: 'resized, tablet 1280x500',
        kind: 'resized',
        width: 1280,
        height: 500,
    },
    {
        name: 'resized, phone 390x400',
        kind: 'resized',
        width: 390,
        height: 400,
    },
    {
        name: 'covered, tablet 1280x800, 420 visible',
        kind: 'covered',
        width: 1280,
        height: 800,
        visible: 420,
    },
    {
        name: 'covered, phone 390x800, 380 visible',
        kind: 'covered',
        width: 390,
        height: 800,
        visible: 380,
    },
];

type KeyboardApi = {
    __keyboard(height: number | null, offsetTop?: number): void;
    __pan(offsetTop: number): void;
};

/** Replaces window.visualViewport with a stand-in; without a call it follows the window like the real one. */
export async function installVisualViewport(
    context: BrowserContext,
): Promise<void> {
    await context.addInitScript(() => {
        const real = window.visualViewport;
        const target = new EventTarget();
        let height: number | null = null;
        let top = 0;
        const stand = {
            get height() {
                return height ?? real?.height ?? window.innerHeight;
            },
            get offsetTop() {
                return top;
            },
            offsetLeft: 0,
            pageTop: 0,
            pageLeft: 0,
            scale: 1,
            get width() {
                return window.innerWidth;
            },
            addEventListener: target.addEventListener.bind(target),
            removeEventListener: target.removeEventListener.bind(target),
            dispatchEvent: target.dispatchEvent.bind(target),
        };
        Object.defineProperty(window, 'visualViewport', {
            configurable: true,
            value: stand,
        });
        window.addEventListener('resize', () =>
            target.dispatchEvent(new Event('resize')),
        );
        const api = window as unknown as KeyboardApi;
        // The keyboard opens: the visual viewport gets shorter (and, as on iOS,
        // may sit lower in the layout viewport).
        api.__keyboard = (h, offsetTop = 0) => {
            height = h;
            top = offsetTop;
            target.dispatchEvent(new Event('resize'));
        };
        // The browser scrolls the visual viewport inside the layout viewport:
        // only a `scroll` event, no `resize`.
        api.__pan = (offsetTop) => {
            top = offsetTop;
            target.dispatchEvent(new Event('scroll'));
        };
    });
}

/** Sets the screen of the mode with the keyboard closed. */
export async function prepareKeyboard(
    page: Page,
    mode: KeyboardMode,
): Promise<void> {
    await page.evaluate(() =>
        (window as unknown as KeyboardApi).__keyboard?.(null),
    );
    await page.setViewportSize({ width: mode.width, height: mode.height });
}

/** Opens the keyboard: a no-op when resized (the window is already short), shrinks the visual viewport when covered. */
export async function openKeyboard(
    page: Page,
    mode: KeyboardMode,
): Promise<void> {
    if (mode.kind === 'covered') {
        await page.evaluate(
            (h) => (window as unknown as KeyboardApi).__keyboard(h),
            mode.visible!,
        );
    }
}

/** What the person sees: the visual viewport, in layout viewport coordinates. */
const visibleArea = (page: Page) =>
    page.evaluate(() => ({
        top: window.visualViewport!.offsetTop,
        bottom:
            window.visualViewport!.offsetTop + window.visualViewport!.height,
    }));

/** Asserts that the element lies inside the visible area, above the keyboard. */
export async function expectInSight(
    what: Locator,
    name = what.toString(),
): Promise<void> {
    const page = what.page();
    await expect(what, `${name} is visible`).toBeVisible();
    const box = await what.boundingBox();
    const view = await visibleArea(page);
    expect(box, `${name} has a box`).not.toBeNull();
    expect(
        box!.y,
        `${name} starts below the top of the visible area (${view.top})`,
    ).toBeGreaterThanOrEqual(view.top - 1);
    expect(
        box!.y + box!.height,
        `${name} ends above the keyboard (${view.bottom})`,
    ).toBeLessThanOrEqual(view.bottom + 1);
}

/**
 * Asserts that the whole frame of a dialog lies inside the visible area, above the keyboard, and inside the width of
 * the window. A dialog that does not scroll inside, or a long unbreakable word in its title, pushes its frame out of
 * the screen even when the field and the buttons a case names happen to stay in sight.
 */
export async function expectFrameInSight(
    frame: Locator,
    name = 'the dialog',
): Promise<void> {
    // A dialog slides or scales in (160 to 240 ms): measured on the way, its frame is somewhere else. Wait until two
    // measurements one frame apart agree.
    let before = '';
    await expect
        .poll(
            async () => {
                const now = JSON.stringify(await frame.boundingBox());
                const settled = now === before;
                before = now;

                return settled;
            },
            { message: `${name} stands still`, intervals: [50, 100, 250] },
        )
        .toBe(true);
    await expectInSight(frame, name);
    const box = await frame.boundingBox();
    const width = await frame.page().evaluate(() => window.innerWidth);
    expect(box!.x, `${name} starts inside the window`).toBeGreaterThanOrEqual(
        -1,
    );
    expect(
        box!.x + box!.width,
        `${name} ends inside the width of the window (${width})`,
    ).toBeLessThanOrEqual(width + 1);
}

/** Closes the simulated keyboard and gives the page its normal size back (before a case takes its data away). */
export async function resetKeyboard(page: Page): Promise<void> {
    await page.evaluate(() =>
        (window as unknown as KeyboardApi).__keyboard?.(null),
    );
    await page.setViewportSize({ width: 1280, height: 720 });
}

/**
 * Asserts that a control which need not fit above the keyboard can be reached by scrolling.
 * - resized: the window itself is short, so after scrolling to the control it lies in the visible area.
 * - covered: the layout viewport keeps its height and the person pans the visual viewport inside it (the browser does
 *   so for a focused field), so after scrolling to the control it must lie inside the layout viewport and not
 *   outside the screen; with the control scrolled to the top of the page area it must also not be cut off.
 * A control that no scrolling brings that far (a footer that grows out of the dialog, a page that cannot scroll)
 * fails.
 */
export async function expectReachable(
    what: Locator,
    name: string,
    kind: KeyboardMode['kind'],
): Promise<void> {
    await expect(what, `${name} exists`).toHaveCount(1);
    // Playwright leaves a control that is mostly in view where it is; a person scrolls it fully into the middle.
    await what.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    if (kind === 'resized') {
        await expectInSight(what, `${name} after scrolling to it`);

        return;
    }
    await expect(what, `${name} is visible`).toBeVisible();
    const page = what.page();
    const box = await what.boundingBox();
    const height = await page.evaluate(() => window.innerHeight);
    expect(box, `${name} has a box`).not.toBeNull();
    expect(box!.y, `${name} starts inside the screen`).toBeGreaterThanOrEqual(
        -1,
    );
    expect(
        box!.y + box!.height,
        `${name} ends inside the screen (${height}), where the visual viewport can pan to it`,
    ).toBeLessThanOrEqual(height + 1);
}
