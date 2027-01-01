// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { router } from '@inertiajs/svelte';
import { isReplacedInertia } from './replaced-session';

/**
 * Whether the last reload of a live page failed (no network, a server error). The page keeps showing the data it has;
 * this tells it to say so, with the time of that data, instead of looking current. The next reload that arrives clears
 * it. `shown()` is the time of the data on the page (the last answer). Call it while a component initialises.
 */
export function useReloadFailure(now: () => Date = () => new Date()): {
    since: () => Date | null;
    shown: () => Date;
} {
    let shownAt = $state(now());
    let failed = $state(false);

    $effect(() => {
        const offSuccess = router.on('success', () => {
            shownAt = now();
            failed = false;
        });
        const offNetwork = router.on('networkError', () => {
            failed = true;
        });
        const offHttp = router.on('httpException', (event) => {
            // The session got a new id while the reload ran (lib/replaced-session.ts): the next one arrives.
            if (!isReplacedInertia(event?.detail?.response)) {
                failed = true;
            }
        });

        return () => {
            offSuccess();
            offNetwork();
            offHttp();
        };
    });

    return { since: () => (failed ? shownAt : null), shown: () => shownAt };
}
