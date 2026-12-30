// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { guardHistory, noteAccount } from './history-guard';

function fakeWindow(
    state: unknown,
    type = 'navigate',
    documentAccount?: number | null,
) {
    const listeners: [string, (event: never) => void][] = [];
    const history = {
        state,
        replaceState: vi.fn((next: unknown) => {
            history.state = next;
        }),
    };
    const reload = vi.fn();
    const storage = (items: Map<string, string>) => ({
        getItem: (name: string) => items.get(name) ?? null,
        setItem: (name: string, value: string) => items.set(name, value),
        removeItem: (name: string) => items.delete(name),
    });
    const tab = new Map([
        ['historyKey', 'key'],
        ['historyIv', 'iv'],
    ]);
    const shared = new Map<string, string>();
    const script =
        documentAccount === undefined
            ? null
            : {
                  textContent: JSON.stringify({
                      props: { accountId: documentAccount },
                  }),
              };
    const win = {
        document: { querySelector: () => script },
        sessionStorage: storage(tab),
        localStorage: storage(shared),
        history,
        location: { reload },
        performance: { getEntriesByType: () => [{ type }] },
        addEventListener: (name: string, listener: (event: never) => void) =>
            listeners.push([name, listener]),
    } as unknown as Window;
    const emit = (name: string, event: object) =>
        listeners
            .filter(([type]) => type === name)
            .forEach(([, listener]) => listener(event as never));
    const pop = (next: unknown) => {
        const stopImmediatePropagation = vi.fn();
        emit('popstate', { state: next, stopImmediatePropagation });

        return stopImmediatePropagation;
    };
    const show = (persisted: boolean) => emit('pageshow', { persisted });

    return { win, history, reload, pop, show, tab, shared };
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

describe('the account of a tab', () => {
    it.each([
        ['another account', 8],
        ['nobody', null],
    ])('drops the key of the tab once an answer is for %s', (_name, next) => {
        const { win, tab } = fakeWindow(null);
        noteAccount(7, win);

        noteAccount(next, win);

        expect(tab.has('historyKey')).toBe(false);
        expect(tab.has('historyIv')).toBe(false);
    });

    it('keeps the key on the first page and while the account stays', () => {
        const { win, tab } = fakeWindow(null);

        noteAccount(7, win);
        noteAccount(7, win);

        expect(tab.has('historyKey')).toBe(true);
    });

    it('drops the key before going back once another tab heard of another account', () => {
        const { win, tab, shared, pop } = fakeWindow(null);
        noteAccount(7, win);
        guardHistory(win);
        shared.set('tesserarr.last-account', '8');

        const stop = pop(sealed);

        expect(tab.has('historyKey')).toBe(false);
        // Inertia cannot read the entry any more and asks the server.
        expect(stop).not.toHaveBeenCalled();
    });

    it('keeps the key when going back in step with the other tabs', () => {
        const { win, tab, pop } = fakeWindow(null);
        noteAccount(7, win);
        guardHistory(win);

        pop(sealed);

        expect(tab.has('historyKey')).toBe(true);
    });

    it('takes the account of the document first: a sign-in that ended drops the key before the page is shown', () => {
        const { win, tab } = fakeWindow(sealed, 'back_forward', null);
        noteAccount(7, win);

        guardHistory(win);

        expect(tab.has('historyKey')).toBe(false);
    });

    it('keeps the key of a document of the same account', () => {
        const { win, tab } = fakeWindow(sealed, 'back_forward', 7);
        noteAccount(7, win);

        guardHistory(win);

        expect(tab.has('historyKey')).toBe(true);
    });
});

describe('a document the browser kept', () => {
    it('is loaded again, and loses the key when the tab is behind', () => {
        const { win, tab, shared, reload, show } = fakeWindow(null);
        noteAccount(7, win);
        guardHistory(win);
        shared.set('tesserarr.last-account', '');

        show(true);

        expect(tab.has('historyKey')).toBe(false);
        expect(reload).toHaveBeenCalled();
    });

    it('is left alone when it was loaded from the server', () => {
        const { win, reload, show } = fakeWindow(null);
        guardHistory(win);

        show(false);

        expect(reload).not.toHaveBeenCalled();
    });
});
