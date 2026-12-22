// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    listRoom,
    scrollToReveal,
    readViewport,
    subscribeViewport,
    trackVisibleViewport,
} from './viewport';

/** A window with a visual viewport a test can shrink like a keyboard would. */
function fakeWindow(withVisual = true) {
    const win = new EventTarget() as EventTarget & {
        innerHeight: number;
        visualViewport:
            | (EventTarget & { height: number; offsetTop: number })
            | null;
    };
    win.innerHeight = 800;
    const vv = Object.assign(new EventTarget(), { height: 800, offsetTop: 0 });
    win.visualViewport = withVisual ? vv : null;

    return {
        win: win as unknown as Window,
        keyboard: (height: number, offsetTop = 0) => {
            vv.height = height;
            vv.offsetTop = offsetTop;
            vv.dispatchEvent(new Event('resize'));
        },
        pan: (offsetTop: number) => {
            vv.offsetTop = offsetTop;
            vv.dispatchEvent(new Event('scroll'));
        },
        resize: (height: number) => {
            win.innerHeight = height;
            win.dispatchEvent(new Event('resize'));
        },
    };
}

describe('readViewport', () => {
    it('reads the visual viewport', () => {
        const { win, keyboard } = fakeWindow();
        keyboard(380, 12);
        expect(readViewport(win)).toEqual({ height: 380, offsetTop: 12 });
    });

    it('falls back to innerHeight without a visual viewport', () => {
        const { win } = fakeWindow(false);
        expect(readViewport(win)).toEqual({ height: 800, offsetTop: 0 });
    });
});

describe('trackVisibleViewport', () => {
    it('publishes --vvh and --vv-top and follows the keyboard', () => {
        const root = document.createElement('div');
        const { win, keyboard, pan } = fakeWindow();
        const stop = trackVisibleViewport(root, win);
        expect(root.style.getPropertyValue('--vvh')).toBe('800px');

        keyboard(420);
        expect(root.style.getPropertyValue('--vvh')).toBe('420px');
        pan(30);
        expect(root.style.getPropertyValue('--vv-top')).toBe('30px');

        stop();
        expect(root.style.getPropertyValue('--vvh')).toBe('');
        keyboard(300);
        expect(root.style.getPropertyValue('--vvh')).toBe('');
    });

    it('follows a resized window without a visual viewport', () => {
        const root = document.createElement('div');
        const { win, resize } = fakeWindow(false);
        trackVisibleViewport(root, win);
        resize(500);
        expect(root.style.getPropertyValue('--vvh')).toBe('500px');
    });
});

describe('subscribeViewport', () => {
    it('stops calling after the unsubscribe', () => {
        const { win, keyboard } = fakeWindow();
        let calls = 0;
        const stop = subscribeViewport(() => calls++, win);
        keyboard(400);
        stop();
        keyboard(300);
        expect(calls).toBe(1);
    });
});

describe('listRoom', () => {
    const opts = { gap: 4, max: 320, option: 44 };

    it('puts the list below the field when there is room', () => {
        expect(
            listRoom(
                { top: 100, bottom: 144 },
                { height: 800, offsetTop: 0 },
                opts,
            ),
        ).toEqual({ placement: 'bottom', maxHeight: 320 });
    });

    it('flips the list above the field when the keyboard leaves too little below', () => {
        expect(
            listRoom(
                { top: 300, bottom: 344 },
                { height: 400, offsetTop: 0 },
                opts,
            ),
        ).toEqual({ placement: 'top', maxHeight: 296 });
    });

    it('never makes the list shorter than two options', () => {
        expect(
            listRoom(
                { top: 10, bottom: 54 },
                { height: 60, offsetTop: 0 },
                opts,
            ).maxHeight,
        ).toBe(88);
    });
});

describe('scrollToReveal', () => {
    const view = { offsetTop: 0, height: 420 };

    it('does nothing for a field that is in sight', () => {
        expect(scrollToReveal({ top: 100, bottom: 150 }, view, 56)).toBe(0);
    });

    it('scrolls down by what is missing above the covered bar and the margin', () => {
        // limit = 420 - 56 - 8 = 356; the field ends at 470.
        expect(scrollToReveal({ top: 420, bottom: 470 }, view, 56)).toBe(114);
    });

    it('scrolls up for a field above the visible area', () => {
        expect(scrollToReveal({ top: -30, bottom: 20 }, view)).toBe(-38);
    });

    it('lets the top of the field win when the area is too short for it', () => {
        expect(scrollToReveal({ top: 300, bottom: 700 }, view, 56)).toBe(292);
    });

    it('counts from where the visible area starts', () => {
        expect(
            scrollToReveal(
                { top: 500, bottom: 550 },
                { offsetTop: 100, height: 420 },
                0,
            ),
        ).toBe(38);
    });
});
