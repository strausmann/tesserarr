// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { guardHistory } from './history-guard';

function fakeWindow(state: unknown, type = 'navigate') {
    const listeners: ((event: PopStateEvent) => void)[] = [];
    const history = {
        state,
        replaceState: vi.fn((next: unknown) => {
            history.state = next;
        }),
    };
    const reload = vi.fn();
    const win = {
        history,
        location: { reload },
        performance: { getEntriesByType: () => [{ type }] },
        addEventListener: (
            _type: string,
            listener: (event: PopStateEvent) => void,
        ) => listeners.push(listener),
    } as unknown as Window;
    const pop = (next: unknown) => {
        const stopImmediatePropagation = vi.fn();
        listeners.forEach((listener) =>
            listener({
                state: next,
                stopImmediatePropagation,
            } as unknown as PopStateEvent),
        );

        return stopImmediatePropagation;
    };

    return { win, history, reload, pop };
}

const clear = { page: { component: 'admin/Users', props: { users: [] } } };
const sealed = { page: new ArrayBuffer(8) };

describe('guardHistory', () => {
    it('asks the server again for a page the browser kept in the clear', () => {
        const { win, reload, pop } = fakeWindow(null);
        guardHistory(win);

        const stop = pop(clear);

        expect(stop).toHaveBeenCalled();
        expect(reload).toHaveBeenCalled();
    });

    it.each([
        ['an encrypted entry', sealed],
        ['an entry without a page', { scrollRegions: [] }],
        ['no entry', null],
    ])('leaves %s to Inertia', (_name, state) => {
        const { win, reload, pop } = fakeWindow(null);
        guardHistory(win);

        const stop = pop(state);

        expect(stop).not.toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();
    });

    it('drops a clear entry of a page loaded by going back or forward', () => {
        const { win, history } = fakeWindow(clear, 'back_forward');

        guardHistory(win);

        expect(history.state).toBeNull();
    });

    it.each([
        ['an encrypted entry', sealed, 'back_forward'],
        ['a page reached by a link', clear, 'navigate'],
        ['a reload', clear, 'reload'],
    ])('keeps %s', (_name, state, type) => {
        const { win, history } = fakeWindow(state, type);

        guardHistory(win);

        expect(history.replaceState).not.toHaveBeenCalled();
    });
});
