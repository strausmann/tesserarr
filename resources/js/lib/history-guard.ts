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

const forget = (win: Window) =>
    KEY_ITEMS.forEach((item) => win.sessionStorage.removeItem(item));

/** The account an answer of the server was for (null: nobody): pages kept for another one are dropped. */
export function noteAccount(
    account: number | string | null,
    win: Window = window,
): void {
    const owner = String(account ?? '');
    const before = win.sessionStorage.getItem(TAB_ACCOUNT);
    if (before !== null && before !== owner) {
        forget(win);
    }
    win.sessionStorage.setItem(TAB_ACCOUNT, owner);
    win.localStorage.setItem(LAST_ACCOUNT, owner);
}

/** Another tab heard of another account than this one belongs to. */
function dropIfBehind(win: Window): void {
    const tab = win.sessionStorage.getItem(TAB_ACCOUNT);
    const last = win.localStorage.getItem(LAST_ACCOUNT);
    if (tab !== null && last !== null && tab !== last) {
        forget(win);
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
    const { props } = JSON.parse(script.textContent) as {
        props: { accountId?: number | null };
    };
    noteAccount(props.accountId ?? null, win);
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

    win.addEventListener('popstate', (event) => {
        dropIfBehind(win);
        if (isClear(event.state)) {
            event.stopImmediatePropagation();
            win.location.reload();
        }
    });
    // Back to a whole document the browser kept (bfcache): no request was made and its page is on the screen.
    win.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            dropIfBehind(win);
            win.location.reload();
        }
    });
}
