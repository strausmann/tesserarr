// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { router as inertia } from '@inertiajs/svelte';

/**
 * Holds back a change that is on its way already: Enter and then a click on the same button must send once. Inertia
 * would cancel the first visit for the second, and the refusal the server flashed for the first is used up by a
 * redirect nobody sees: the second answer comes without errors and the dialog closes as if it had worked.
 */
type Visit = {
    id?: string;
    method: string;
    url: URL | string;
    data: unknown;
    async?: boolean;
};

/** What makes two visits the same, or null for one that is never held back. */
function sameness(visit: Visit): string | null {
    return visit.async ||
        visit.method === 'get' ||
        visit.data instanceof FormData
        ? null
        : JSON.stringify([visit.method, String(visit.url), visit.data]);
}

/** Returns the function that stops watching. */
export function watchDoubleSends(
    router: Pick<typeof inertia, 'on'>,
): () => void {
    const listen = (
        type: 'before' | 'start' | 'finish',
        handler: (visit: Visit) => boolean | void,
    ): (() => void) =>
        router.on(type, (event) =>
            handler(
                (event as unknown as CustomEvent<{ visit: Visit }>).detail
                    .visit,
            ),
        );
    const running = new Map<string, string>();

    const stops = [
        listen('before', (visit) => {
            const key = sameness(visit);

            return key === null || ![...running.values()].includes(key);
        }),
        listen('start', (visit) => {
            const key = sameness(visit);
            if (key !== null) {
                running.set(visit.id ?? '', key);
            }
        }),
        listen('finish', (visit) => {
            running.delete(visit.id ?? '');
        }),
    ];

    return () => stops.forEach((stop) => stop());
}
