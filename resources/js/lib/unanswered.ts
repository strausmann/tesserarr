// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from './i18n';

/**
 * Requests without a usable answer: no network, a restart, a fault of the server. The flows with a place of their
 * own for a message read `requestFailedText` there. Inertia visits and forms say nothing at all when no answer
 * comes, so `sayUnanswered` tells it for all of them with one toast. (An error answer of a visit opens Inertia's
 * window with the error page of the server.)
 */
export const requestFailedText = (): string => t('request.failed');

/** The part of Inertia's `router` that is used. */
export interface NetworkErrorSource {
    on: (event: 'networkError', handler: (event: Event) => void) => () => void;
}

/** Returns the function that stops watching. */
export function sayUnanswered(router: NetworkErrorSource): () => void {
    return router.on('networkError', (event) => {
        // Handled: Inertia does not reject the visit on top of it.
        event.preventDefault();
        // The same id each time: background reloads during an outage do not stack up toasts.
        toast.error(requestFailedText(), { id: 'request-failed' });
    });
}
