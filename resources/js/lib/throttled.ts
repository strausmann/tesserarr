// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from '@/lib/i18n';

/**
 * "Too many tries": a 429 is the server limiting the rate, not a fault, and the page says so wherever a request
 * is sent (the session API through appFetch, the Inertia visits and forms through its http client). The call
 * site keeps its own message where it has a better one (the registration of a satellite); this toast is the
 * one every site has, so no 429 passes as "could not be saved".
 */
export const THROTTLED_STATUS = 429;

/** One toast for a burst: the same limit answers every request of it. */
const TOAST_GAP_MS = 4_000;

let lastShown = Number.NEGATIVE_INFINITY;

/** Whether a status is the server's rate limit. */
export function isThrottled(status: number | undefined): boolean {
    return status === THROTTLED_STATUS;
}

/** Tells that too many requests were sent, at most once in a few seconds. */
export function notifyThrottled(
    now: number = Date.now(),
    show: (message: string) => unknown = (message) => toast.error(message),
): boolean {
    if (now - lastShown < TOAST_GAP_MS) {
        return false;
    }
    lastShown = now;
    show(t('request.throttled'));

    return true;
}

/** The part of Inertia's `http` the watch hooks into: a visit or form that failed with a status. */
export interface ErrorSource {
    onError: (handler: (error: unknown) => void) => () => void;
}

/** Tells a 429 of an Inertia visit, reload or form; returns the function that stops watching. */
export function watchThrottled(
    http: ErrorSource,
    show: () => unknown = () => notifyThrottled(),
): () => void {
    return http.onError((error) => {
        const status = (error as { response?: { status?: number } })?.response
            ?.status;
        if (isThrottled(status)) {
            show();
        }
    });
}

/** For the tests: forgets the last toast. */
export function resetThrottledNotice(): void {
    lastShown = Number.NEGATIVE_INFINITY;
}
