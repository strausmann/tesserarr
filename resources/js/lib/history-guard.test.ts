// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    guardHistory,
    judge,
    noteAccount,
    timeRequests,
} from './history-guard';
import type { Visits } from './history-guard';

function fakeWindow(
    state: unknown,
    type = 'navigate',
    documentAccount?: number | null,
    timing?: { timeOrigin: number; requestStart: number },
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
    let tick = () => {};
    const script =
        documentAccount === undefined
            ? null
            : {
                  textContent: JSON.stringify({
                      props: { accountId: documentAccount },
                  }),
              };
    const win = {
        document: {
            querySelector: () => script,
            addEventListener: (
                name: string,
                listener: (event: never) => void,
            ) => listeners.push([name, listener]),
        },
        setInterval: (run: () => void) => {
            tick = run;
        },
        sessionStorage: storage(tab),
        localStorage: storage(shared),
        history,
        location: { reload },
        performance: {
            timeOrigin: timing?.timeOrigin,
            getEntriesByType: () => [
                { type, requestStart: timing?.requestStart },
            ],
        },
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

    const wake = () => emit('visibilitychange', {});
    const timer = () => tick();
    const last = (account: string, heard = 0) =>
        shared.set('tesserarr.last-answer', JSON.stringify({ account, heard }));

    return { win, history, reload, pop, show, wake, timer, last, tab, shared };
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
        noteAccount({ accountId: 7 }, win);

        noteAccount({ accountId: next }, win);

        expect(tab.has('historyKey')).toBe(false);
        expect(tab.has('historyIv')).toBe(false);
    });

    it('keeps the key on the first page and while the account stays', () => {
        const { win, tab } = fakeWindow(null);

        noteAccount({ accountId: 7 }, win);
        noteAccount({ accountId: 7 }, win);

        expect(tab.has('historyKey')).toBe(true);
    });

    it('drops the key before going back once another tab heard of another account', () => {
        const { win, tab, last, pop } = fakeWindow(null);
        noteAccount({ accountId: 7 }, win);
        guardHistory(win);
        last('8');

        const stop = pop(sealed);

        expect(tab.has('historyKey')).toBe(false);
        // Inertia cannot read the entry any more and asks the server.
        expect(stop).not.toHaveBeenCalled();
    });

    it('keeps the key when going back in step with the other tabs', () => {
        const { win, tab, pop } = fakeWindow(null);
        noteAccount({ accountId: 7 }, win);
        guardHistory(win);

        pop(sealed);

        expect(tab.has('historyKey')).toBe(true);
    });

    it('takes the account of the document first: a sign-in that ended drops the key before the page is shown', () => {
        const { win, tab } = fakeWindow(sealed, 'back_forward', null);
        noteAccount({ accountId: 7 }, win);

        guardHistory(win);

        expect(tab.has('historyKey')).toBe(false);
    });

    it('keeps the key of a document of the same account', () => {
        const { win, tab } = fakeWindow(sealed, 'back_forward', 7);
        noteAccount({ accountId: 7 }, win);

        guardHistory(win);

        expect(tab.has('historyKey')).toBe(true);
    });
});

describe('the decision for a page of the server', () => {
    const now = 1_000;
    const noted = {
        nothing: null,
        unreadable: undefined,
        'a time ahead of the clock': { account: '7', heard: 1_001 },
        'the same account': { account: '7', heard: 500 },
        'another account': { account: '8', heard: 500 },
    };
    const asked = { before: 499, after: 500, unknown: undefined };

    // Every combination; the verdict of each, asked before / after / unknown.
    it.each([
        ['nothing', false, 'anew', 'anew', 'anew'],
        ['nothing', true, 'anew', 'anew', 'anew'],
        ['unreadable', false, 'reset', 'reset', 'reset'],
        ['unreadable', true, 'reset', 'reset', 'reset'],
        ['a time ahead of the clock', false, 'reset', 'reset', 'reset'],
        ['a time ahead of the clock', true, 'reset', 'reset', 'reset'],
        ['the same account', false, 'keep', 'keep', 'keep'],
        ['the same account', true, 'keep', 'keep', 'keep'],
        ['another account', false, 'stale', 'anew', 'anew'],
        ['another account', true, 'anew', 'anew', 'anew'],
    ] as const)(
        'noted %s, loaded again %s',
        (stored, reloaded, before, after, unknown) => {
            const verdict = (askedAt: number | undefined) =>
                judge(noted[stored], '7', askedAt, now, reloaded);

            expect([
                verdict(asked.before),
                verdict(asked.after),
                verdict(asked.unknown),
            ]).toEqual([before, after, unknown]);
        },
    );
});

describe('a stale page', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    function at(time: number) {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(time);
    }

    // In the order of the tab: a stale answer, the reload it asks for, a second one, the document that comes of the
    // reload, and a stale answer again.
    it('excuses the one document that comes of the reload, and no answer before or after it', () => {
        const { win, reload, tab, shared, last } = fakeWindow(
            null,
            'navigate',
            7,
            { timeOrigin: 0, requestStart: 199_000 },
        );
        const stored = () => shared.get('tesserarr.last-answer');
        at(202_000);
        tab.set('tesserarr.tab-account', '7');
        last('', 200_000);
        const stale = { accountId: 7, askedAt: 199_000 };

        expect(noteAccount(stale, win)).toBe(false);
        expect(tab.has('historyKey')).toBe(false);
        expect(tab.has('tesserarr.reloaded')).toBe(true);
        // The mark does not excuse the next one, and the document that asked to be loaded again notes nothing.
        expect(noteAccount(stale, win)).toBe(false);
        expect(noteAccount({ accountId: 7, askedAt: 201_000 }, win)).toBe(
            false,
        );
        expect(stored()).toContain('"account":""');

        const next = Object.assign({}, win) as Window;
        guardHistory(next);

        expect(reload).not.toHaveBeenCalled();
        expect(tab.has('tesserarr.reloaded')).toBe(false);
        expect(stored()).toContain('"account":"7"');
        expect(noteAccount({ accountId: 8, askedAt: 199_000 }, next)).toBe(
            false,
        );
        expect(stored()).toContain('"account":"7"');
    });

    it('is not excused by a mark left in the tab: that is for a document only', () => {
        const { win, tab, last } = fakeWindow(null);
        at(202_000);
        last('', 200_000);
        tab.set('tesserarr.reloaded', '1');

        expect(noteAccount({ accountId: 7, askedAt: 199_000 }, win)).toBe(
            false,
        );
    });

    // A document asked for before another tab signed out, run after that.
    it.each([
        ['asked for before the sign-out', 199_000, 1],
        ['asked for after it', 201_000, 0],
    ])('as a document %s', (_name, requestStart, reloads) => {
        const { win, reload, shared, tab, last } = fakeWindow(
            null,
            'navigate',
            7,
            { timeOrigin: 0, requestStart },
        );
        at(202_000);
        tab.set('tesserarr.tab-account', '7');
        last('', 200_000);

        guardHistory(win);

        expect(reload).toHaveBeenCalledTimes(reloads);
        expect(shared.get('tesserarr.last-answer')).toContain(
            reloads ? '"account":""' : '"account":"7"',
        );
        expect(tab.has('historyKey')).toBe(reloads === 0);
    });

    it('is not the sign-out asked for while another answer of the account came in', () => {
        const { win } = fakeWindow(null);
        at(200_000);
        noteAccount({ accountId: 7 }, win);
        vi.setSystemTime(300_000);
        noteAccount({ accountId: 7, askedAt: 290_000 }, win);

        expect(noteAccount({ accountId: null, askedAt: 250_000 }, win)).toBe(
            true,
        );
    });

    it('is not one after the clock was set back: the note is written anew and the key dropped', () => {
        const { win, shared, tab } = fakeWindow(null);
        at(1_000_000);
        noteAccount({ accountId: 7 }, win);
        vi.setSystemTime(900_000);

        expect(noteAccount({ accountId: 7, askedAt: 900_000 }, win)).toBe(true);

        expect(tab.has('historyKey')).toBe(false);
        expect(shared.get('tesserarr.last-answer')).toBe(
            '{"account":"7","heard":900000}',
        );
    });

    it('knows when the request was sent, also after Inertia copied the visit', () => {
        let asked!: (visit: object, config: object) => object;
        let answered!: (
            visit: object,
            response: { data: unknown },
        ) => { data: unknown };
        timeRequests({
            onVisitRequest: (handler: never) => (asked = handler),
            onVisitResponse: (handler: never) => (answered = handler),
        } as unknown as Visits);
        at(5_000);
        const visit = {};
        asked(visit, {});
        vi.setSystemTime(9_000);

        expect(answered({ ...visit }, { data: {} }).data).toEqual({
            askedAt: 5_000,
        });
        expect(answered(visit, { data: 'not a page' }).data).toBe('not a page');
    });
});

describe('a sign-in that runs out without an answer', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    function signedIn() {
        vi.useFakeTimers({ toFake: ['Date'] });
        const fake = fakeWindow(null);
        guardHistory(fake.win);
        noteAccount({ accountId: 7, sessionSeconds: 7200 }, fake.win);

        return fake;
    }

    it.each([
        ['the timer', (fake: ReturnType<typeof fakeWindow>) => fake.timer()],
        ['the tab shown again', (fake) => fake.wake()],
        ['going back', (fake) => fake.pop(sealed)],
    ] as [string, (fake: ReturnType<typeof fakeWindow>) => void][])(
        'drops the key on %s, by the clock',
        (_name, happens) => {
            const fake = signedIn();
            vi.setSystemTime(Date.now() + 7199_000);
            happens(fake);
            expect(fake.tab.has('historyKey')).toBe(true);

            vi.setSystemTime(Date.now() + 1000);
            happens(fake);

            expect(fake.tab.has('historyKey')).toBe(false);
        },
    );
});

describe('a storage that cannot be read', () => {
    it.each([
        ['the form of an earlier build', '7'],
        ['broken JSON', '{"account":'],
        ['another form', '{"account":7,"heard":"now"}'],
        ['nothing in it', 'null'],
    ])(
        'with %s matches nobody, and the other checks still run',
        (_name, value) => {
            const { win, tab, shared, pop } = fakeWindow(null);
            guardHistory(win);
            noteAccount({ accountId: 7 }, win);
            shared.set('tesserarr.last-answer', value);

            const stop = pop(clear);

            expect(tab.has('historyKey')).toBe(false);
            expect(stop).toHaveBeenCalled();

            tab.set('historyKey', 'key');
            shared.set('tesserarr.last-answer', value);
            expect(noteAccount({ accountId: 7 }, win)).toBe(true);
            expect(tab.has('historyKey')).toBe(false);
            // Written anew in the right form.
            expect(shared.get('tesserarr.last-answer')).toMatch(
                /^\{"account":"7","heard":\d+\}$/,
            );
        },
    );

    it.each(['localStorage', 'sessionStorage'] as const)(
        'where access to %s throws drops the key, reloads nothing on its own and still guards the history',
        (store) => {
            const { win, reload, pop, tab, timer, wake, show } =
                fakeWindow(null);
            const blocked = () => {
                throw new Error('SecurityError');
            };
            Object.defineProperty(win, store, {
                get:
                    store === 'localStorage'
                        ? blocked
                        : () => ({
                              getItem: blocked,
                              setItem: blocked,
                              removeItem: (name: string) => tab.delete(name),
                          }),
            });

            guardHistory(win);
            expect(noteAccount({ accountId: 7 }, win)).toBe(true);
            expect(tab.has('historyKey')).toBe(false);
            timer();
            wake();
            show(false);
            expect(reload).not.toHaveBeenCalled();

            expect(pop(clear)).toHaveBeenCalled();
            expect(reload).toHaveBeenCalledTimes(1);
        },
    );
});

describe('a document the browser kept', () => {
    it('is loaded again when it shows an account, and loses the key when the tab is behind', () => {
        const { win, tab, last, reload, show } = fakeWindow(null);
        noteAccount({ accountId: 7 }, win);
        guardHistory(win);
        last('');

        show(true);

        expect(tab.has('historyKey')).toBe(false);
        expect(reload).toHaveBeenCalled();
    });

    // An invitation or a confirmation link: its token lives in the memory of the document only.
    it('is left as it is when it shows no account, also after another document of the tab signed in', () => {
        const { win, reload, show, shared, tab } = fakeWindow(
            null,
            'navigate',
            null,
        );
        guardHistory(win);
        tab.set('tesserarr.tab-account', '7');
        shared.set('tesserarr.last-answer', '{"account":"7","heard":300}');

        show(true);

        expect(reload).not.toHaveBeenCalled();
    });

    it('is left alone when it was loaded from the server', () => {
        const { win, reload, show } = fakeWindow(null);
        guardHistory(win);

        show(false);

        expect(reload).not.toHaveBeenCalled();
    });
});
