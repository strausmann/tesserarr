// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Below this width a list is a stack of cards, from it on a table (task P13, issue #282). 900 px leaves room for the
 * sidebar and four columns; a table of more columns would scroll sideways.
 */
export const COMPACT_QUERY = '(max-width: 899.98px)';

/**
 * Whether the screen is narrower than a table can use. It follows the window while the page is open (a phone turned
 * sideways, a window dragged narrower). Without `matchMedia` (a test environment) it is false, so a table is drawn.
 */
export function useCompact(): { readonly matches: boolean } {
    const list =
        typeof window !== 'undefined' && typeof window.matchMedia === 'function'
            ? window.matchMedia(COMPACT_QUERY)
            : null;
    let matches = $state(list?.matches ?? false);

    $effect(() => {
        if (!list) {
            return;
        }
        const update = (): void => {
            matches = list.matches;
        };
        update();
        list.addEventListener('change', update);

        return () => list.removeEventListener('change', update);
    });

    return {
        get matches() {
            return matches;
        },
    };
}
