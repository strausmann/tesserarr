// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Inertia keeps the pages a person has seen in the browser's history and shows them again on Back, without asking
// the server: also after signing out. The server has Inertia encrypt these entries and clear the key at sign-out
// (HandleInertiaRequests). Encryption needs a secure context (https or localhost); over plain http the entries are
// in the clear, so they are never shown: the page is loaded from the server, which decides who may see it now.

/** An entry that holds a page anybody at this browser can read: there is one, and it is not encrypted. */
function isClear(state: unknown): boolean {
    const page = (state as { page?: unknown } | null)?.page;

    return (
        page !== undefined && page !== null && !(page instanceof ArrayBuffer)
    );
}

/** Call before Inertia starts: its own listeners must come after this one. */
export function guardHistory(win: Window = window): void {
    const [entry] = win.performance.getEntriesByType(
        'navigation',
    ) as PerformanceNavigationTiming[];
    // A document loaded by Back or Forward: Inertia would render the kept page over the answer of the server.
    if (entry?.type === 'back_forward' && isClear(win.history.state)) {
        win.history.replaceState(null, '');
    }

    win.addEventListener('popstate', (event) => {
        if (isClear(event.state)) {
            event.stopImmediatePropagation();
            win.location.reload();
        }
    });
}
