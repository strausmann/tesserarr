// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Inertia keeps the pages a person has seen in the browser's history and shows them again on Back, without asking
// the server: also after signing out. The server has Inertia encrypt these entries and clear the key at sign-out
// (HandleInertiaRequests). Encryption needs a secure context (https or localhost); over plain http the entries are
// in the clear, so they are never shown: the page is loaded from the server, which decides who may see it now.

// The key is kept per tab (sessionStorage), and a tab hears only its own answers. So each tab notes which account its
// pages belong to, as the server last said (the shared prop `accountId`, sent with every answer, partial ones included),
// and the browser notes the last one any tab heard of (localStorage). Before the history shows anything, a tab that is
// behind drops its key, and Inertia has to ask the server.

import type { interceptors } from '@inertiajs/core';

/** Where Inertia keeps the key of the history (@inertiajs/core, history.ts). */
const KEY_ITEMS = ['historyKey', 'historyIv'];
const TAB_ACCOUNT = 'tesserarr.tab-account';
/** The last answer any tab heard. Its own name for its own form: a value written by an earlier build is left alone. */
const LAST_ANSWER = 'tesserarr.last-answer';

/** Set while the tab loads a stale page again: the document that comes of it takes it, and is not loaded again. */
const RELOADED = 'tesserarr.reloaded';

/** Without the key Inertia cannot read a kept page and asks the server. */
export function forgetHistory(win: Window = window): void {
    try {
        KEY_ITEMS.forEach((item) => win.sessionStorage.removeItem(item));
    } catch {
        // No storage: there is no key Inertia could read either.
    }
}

/** What an answer of the server says about the sign-in (shared props, HandleInertiaRequests). */
export type Heard = {
    accountId?: number | string | null;
    /** When this browser asked, in milliseconds; unset where that is not known. */
    askedAt?: number;
    /** How long an idle sign-in lasts, in seconds. */
    sessionSeconds?: number | null;
};

/** The account a tab of this browser last heard of, and since when, in milliseconds. */
export type Last = { account: string; heard: number };

/** On the visit itself, so that it goes along when Inertia copies the visit. */
const ASKED = Symbol('askedAt');

/** The part of Inertia's `interceptors` that sees a request and its answer. */
export type Visits = Pick<
    typeof interceptors,
    'onVisitRequest' | 'onVisitResponse'
>;

/** Writes on every page Inertia is answered with when this browser asked for it. */
export function timeRequests(visits: Visits): void {
    visits.onVisitRequest((visit, config) => {
        (visit as { [ASKED]?: number })[ASKED] = Date.now();

        return config;
    });
    visits.onVisitResponse((visit, response) => {
        if (typeof response.data === 'object' && response.data !== null) {
            (response.data as Heard).askedAt = (visit as { [ASKED]?: number })[
                ASKED
            ];
        }

        return response;
    });
}

/** Per document, gone with it, and kept with it when the browser keeps the whole document (bfcache). */
const documents = new WeakMap<
    Window,
    { account: string; heard: number; lifetime: number | null }
>();

/** Null: nothing heard yet. Undefined: what is there cannot be read, so it matches nobody. */
function lastHeard(win: Window): Last | null | undefined {
    try {
        const stored = win.localStorage.getItem(LAST_ANSWER);
        if (stored === null) {
            return null;
        }
        const last = JSON.parse(stored) as Partial<Last> | null;

        return typeof last?.account === 'string' && Number.isFinite(last.heard)
            ? (last as Last)
            : undefined;
    } catch {
        return undefined;
    }
}

/**
 * The one decision for every page of the server: a document, an answer, a partial reload. Only times of this browser
 * are compared. "Reloaded for it" is only ever true for the document that came of a reload, never for an answer.
 *
 * | noted before               | asked            | reloaded for it | verdict                              |
 * |----------------------------|------------------|-----------------|--------------------------------------|
 * | nothing                    | any              | any             | anew: note it                        |
 * | unreadable, or later than now (a clock set back) | any | any | reset: drop the key, note it   |
 * | the same account           | any              | any             | keep: note it, since as before       |
 * | another account            | before the note  | no              | stale: drop the key, note nothing    |
 * | another account            | before the note  | yes             | anew: the server's answer counts     |
 * | another account            | after or unknown | any             | anew                                 |
 */
export function judge(
    last: Last | null | undefined,
    account: string,
    askedAt: number | undefined,
    now: number,
    reloaded: boolean,
): 'keep' | 'anew' | 'reset' | 'stale' {
    if (last === null) {
        return 'anew';
    }
    if (last === undefined || last.heard > now) {
        return 'reset';
    }
    if (last.account === account) {
        return 'keep';
    }

    return askedAt !== undefined && askedAt < last.heard && !reloaded
        ? 'stale'
        : 'anew';
}

/** Per document: it is being loaded again, and takes no further note. */
const reloading = new WeakSet<Window>();

/** Whether this document comes of loading a stale one again. Taken away as it is read: it excuses this one only. */
function takeReload(win: Window): boolean {
    try {
        const reloaded = win.sessionStorage.getItem(RELOADED) !== null;
        win.sessionStorage.removeItem(RELOADED);

        return reloaded;
    } catch {
        return false;
    }
}

/** Notes that the page is loaded again; false where that cannot be noted, and then it is not. */
function noteReload(win: Window): boolean {
    try {
        win.sessionStorage.setItem(RELOADED, '1');

        return true;
    } catch {
        return false;
    }
}

/**
 * Notes who a page of the server was for: pages kept for another one are dropped. False for a stale one, asked for
 * before this browser heard of another account (this tab or any other): it says nothing about who is signed in now,
 * what it shows must not stay, and it is to be loaded again. So is everything that reaches a document after that.
 * `reloaded` is true for the one document that came of such a reload, so that it is not loaded again.
 */
export function noteAccount(
    heard: Heard,
    win: Window = window,
    reloaded = false,
): boolean {
    if (reloading.has(win)) {
        return false;
    }
    const account = String(heard.accountId ?? '');
    const last = lastHeard(win);
    const now = Date.now();
    const verdict = judge(last, account, heard.askedAt, now, reloaded);
    if (verdict === 'reset' || verdict === 'stale') {
        forgetHistory(win);
    }
    if (verdict === 'stale') {
        if (!noteReload(win)) {
            return true;
        }
        reloading.add(win);

        return false;
    }
    try {
        const before = win.sessionStorage.getItem(TAB_ACCOUNT);
        if (before !== null && before !== account) {
            forgetHistory(win);
        }
        win.sessionStorage.setItem(TAB_ACCOUNT, account);
        win.localStorage.setItem(
            LAST_ANSWER,
            // Since when: only a change of the account moves it, so that an answer asked for just before another
            // one of the same account is not stale.
            JSON.stringify({
                account,
                heard: verdict === 'keep' ? last?.heard : now,
            }),
        );
    } catch {
        // Who the kept pages belong to cannot be noted: none is kept.
        forgetHistory(win);
    }
    documents.set(win, {
        account,
        heard: now,
        lifetime: heard.sessionSeconds ?? null,
    });

    return true;
}

/**
 * Drops the key once the sign-in has run out without any answer. By the clock, not by a count of timer runs: a machine
 * that slept wakes up long after.
 */
function dropIfExpired(win: Window): void {
    const own = documents.get(win);
    if (own?.lifetime && Date.now() - own.heard >= own.lifetime * 1000) {
        forgetHistory(win);
    }
}

/** Another tab heard of another account than this one belongs to, or what they heard cannot be read. */
function dropIfBehind(win: Window): void {
    const last = lastHeard(win);
    try {
        const tab = win.sessionStorage.getItem(TAB_ACCOUNT);
        if (
            last === undefined ||
            (tab !== null && last !== null && tab !== last.account)
        ) {
            forgetHistory(win);
        }
    } catch {
        forgetHistory(win);
    }
}

/** When this browser asked for the document, by its own clock. */
function documentAskedAt(win: Window): number | undefined {
    const [entry] = win.performance.getEntriesByType(
        'navigation',
    ) as PerformanceNavigationTiming[];
    const asked = entry?.requestStart || entry?.fetchStart;

    return asked ? win.performance.timeOrigin + asked : undefined;
}

/** The page the server put into this document (@inertiajs/core, initialPage); a stale one is loaded again. */
function noteDocumentAccount(win: Window): void {
    const reloaded = takeReload(win);
    const script = win.document.querySelector(
        'script[data-page="app"][type="application/json"]',
    );
    if (!script?.textContent) {
        return;
    }
    const { props } = JSON.parse(script.textContent) as { props: Heard };
    const heard = { ...props, askedAt: documentAskedAt(win) };
    if (!noteAccount(heard, win, reloaded)) {
        win.location.reload();
    }
}

/** An entry that holds a page anybody at this browser can read: there is one, and it is not encrypted. */
function isClear(state: unknown): boolean {
    const page = (state as { page?: unknown } | null)?.page;

    return (
        page !== undefined && page !== null && !(page instanceof ArrayBuffer)
    );
}

/** Call before Inertia starts: its own listeners must come after these. */
export function guardHistory(win: Window = window): void {
    // A document loaded by Back or Forward renders the kept page over the answer of the server: what the server says
    // now counts first, and a page kept in the clear goes.
    noteDocumentAccount(win);
    const [entry] = win.performance.getEntriesByType(
        'navigation',
    ) as PerformanceNavigationTiming[];
    if (entry?.type === 'back_forward' && isClear(win.history.state)) {
        win.history.replaceState(null, '');
    }

    // The idle time of the sign-in: looked at now and then, when the tab is shown again, and before going back.
    win.setInterval(() => dropIfExpired(win), 30_000);
    win.document.addEventListener('visibilitychange', () => dropIfExpired(win));

    win.addEventListener('popstate', (event) => {
        dropIfExpired(win);
        dropIfBehind(win);
        if (isClear(event.state)) {
            event.stopImmediatePropagation();
            win.location.reload();
        }
    });
    // Back to a whole document the browser kept (bfcache): no request was made and its page is on the screen. A page
    // of an account is asked for again. One without an account stays: it shows nothing to guard, and a page of an
    // invitation or a confirmation link holds the token of the link in memory only, which a reload would lose.
    win.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            dropIfExpired(win);
            dropIfBehind(win);
            if (documents.get(win)?.account !== '') {
                win.location.reload();
            }
        }
    });
}
