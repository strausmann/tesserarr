// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from './i18n';

/**
 * A request the server refuses for its size or shape before it reaches the page (413, 415, 411, 414). A form keeps
 * what was typed and a toast says why; Inertia would open its window with the raw answer instead.
 */
const REASONS: Record<number, string> = {
    411: 'request.not_accepted',
    413: 'request.too_large',
    414: 'request.address_too_long',
    415: 'request.not_accepted',
};

/** The part of Inertia's `router` that is used. */
export interface RefusalSource {
    on: (
        event: 'httpException',
        handler: (
            event: CustomEvent<{ response: { status?: number } }>,
        ) => void,
    ) => () => void;
}

/** Returns the function that stops watching. */
export function sayRefused(router: RefusalSource): () => void {
    return router.on('httpException', (event) => {
        const reason = REASONS[event.detail?.response?.status ?? 0];
        if (reason === undefined) {
            return;
        }
        event.preventDefault();
        toast.error(t(reason), { id: 'request-refused' });
    });
}
