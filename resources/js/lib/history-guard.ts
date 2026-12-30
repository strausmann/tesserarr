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

/** Where Inertia keeps the key of the history (@inertiajs/core, history.ts). */
const KEY_ITEMS = ['historyKey', 'historyIv'];
const TAB_ACCOUNT = 'tesserarr.tab-account';
const LAST_ACCOUNT = 'tesserarr.last-account';

/** Without the key Inertia cannot read a kept page and asks the server. */
export const forgetHistory = (win: Window = window): void =>
    KEY_ITEMS.forEach((item) => win.sessionStorage.removeItem(item));

/** What an answer of the server says about the sign-in (shared props, HandleInertiaRequests). */
export type Heard = {
    accountId?: number | string | null;
    /** When the server looked, in seconds. */
    accountAt?: number;
    /** How long an idle sign-in lasts, in seconds. */
    sessionSeconds?: number | null;
};

/** How much older than the newest one an answer may be and still count as late; more is a clock that was set back. */
const LATE_SECONDS = 300;

type Last = { account: string; at: number };

/** Per document, gone with it, and kept with it when the browser keeps the whole document (bfcache). */
const documents = new WeakMap<
    Window,
    { account: string; heard: number; lifetime: number | null }
>();

function lastHeard(win: Window): Last | null {
    const stored = win.localStorage.getItem(LAST_ACCOUNT);

    return stored === null ? null : (JSON.parse(stored) as Last);
}

/**
 * Notes who an answer of the server was for: pages kept for another one are dropped. False for a late answer, one the
 * server gave about an account before it answered for another one (this tab or any other): it says nothing about who
 * is signed in now, and what it shows must not stay.
 */
export function noteAccount(heard: Heard, win: Window = window): boolean {
    const account = String(heard.accountId ?? '');
    const at = heard.accountAt ?? 0;
    const last = lastHeard(win);
    if (
        last !== null &&
        last.account !== account &&
        at < last.at &&
        last.at - at < LATE_SECONDS
    ) {
        forgetHistory(win);

        return false;
    }
    const before = win.sessionStorage.getItem(TAB_ACCOUNT);
    if (before !== null && before !== account) {
        forgetHistory(win);
    }
    win.sessionStorage.setItem(TAB_ACCOUNT, account);
    win.localStorage.setItem(LAST_ACCOUNT, JSON.stringify({ account, at }));
    documents.set(win, {
        account,
        heard: Date.now(),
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

/** Another tab heard of another account than this one belongs to. */
function dropIfBehind(win: Window): void {
    const tab = win.sessionStorage.getItem(TAB_ACCOUNT);
    const last = lastHeard(win);
    if (tab !== null && last !== null && tab !== last.account) {
        forgetHistory(win);
    }
}

/** The page the server put into this document (@inertiajs/core, initialPage). */
function noteDocumentAccount(win: Window): void {
    const script = win.document.querySelector(
        'script[data-page="app"][type="application/json"]',
    );
    if (!script?.textContent) {
        return;
    }
    const { props } = JSON.parse(script.textContent) as { props: Heard };
    noteAccount(props, win);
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
