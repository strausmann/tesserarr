// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Below 900 px a list is a stack of cards, from it on a table (task P13, issue #282). The sidebar takes 260 px from
 * 1024 px on, so the table of a window of 1024 to 1279 px has less room than one of 900 px: those windows get the
 * cards as well, and the table comes back at 1280 px (worst-case data: a date in a column of 53 px at 1024 px).
 */
export const COMPACT_QUERY =
    '(max-width: 899.98px), (min-width: 1024px) and (max-width: 1279.98px)';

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
