// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from '@/lib/i18n';

/**
 * "Too many tries": a 429 is the server limiting the rate, not a fault. One way for the whole interface
 * (ADR-0024):
 *
 * - The session API (`appFetch`) and the Inertia visits and forms (`watchThrottled`, `keepInertiaQuiet`) say so
 *   with a toast that names the wait from `Retry-After` ("in about 40 seconds", "in about 20 minutes"; without
 *   the header, neutral).
 * - A flow that has its own place for a message (the confirmation dialog, the second factor, the passkey client)
 *   reads the same text with `throttledText` and shows it there, and asks `appFetch` not to toast: one message
 *   per action.
 * - A caller that gets a 429 reports no fault of its own ("could not be reached") and does not retry at once.
 */
export const THROTTLED_STATUS = 429;

/** One toast for a burst: the same limit answers every request of it. */
const TOAST_GAP_MS = 4_000;

let lastShown = Number.NEGATIVE_INFINITY;

/** Whether a status is the server's rate limit. */
export function isThrottled(status: number | undefined): boolean {
    return status === THROTTLED_STATUS;
}

/** Whether a failure thrown by a request helper carries the status 429 (GrantError, LevelError). */
export function isThrottledError(error: unknown): boolean {
    return (
        typeof error === 'object' &&
        error !== null &&
        isThrottled((error as { status?: number }).status)
    );
}

/** The seconds of `Retry-After` (Headers, or the plain object of Inertia's response), or null without a usable value. */
export function retryAfter(
    headers: Headers | Record<string, string> | undefined | null,
): number | null {
    if (!headers) {
        return null;
    }
    const value =
        headers instanceof Headers
            ? headers.get('retry-after')
            : (Object.entries(headers).find(
                  ([name]) => name.toLowerCase() === 'retry-after',
              )?.[1] ?? null);
    if (value === null || !/^\d{1,7}$/.test(value.trim())) {
        return null;
    }

    return Number(value.trim());
}

/** Ninety seconds, ninety minutes and a day: where the wait is said in the next unit, and where it is no longer said. */
const MINUTES_FROM = 90;
const HOURS_FROM = 90 * 60;
const NEUTRAL_FROM = 24 * 60 * 60;

/**
 * The message for a rate limit, with the wait when it is known: a few seconds are rounded up to five, from ninety
 * seconds on it is said in minutes, from ninety minutes in hours, and from a day on (or for a value that makes no
 * sense) not at all: "in about 166667 minutes" tells nobody anything.
 */
export function throttledText(seconds: number | null = null): string {
    if (seconds === null || seconds <= 0 || seconds >= NEUTRAL_FROM) {
        return t('request.throttled');
    }
    if (seconds >= HOURS_FROM) {
        return t('request.throttled_hours', {
            hours: String(Math.ceil(seconds / 3600)),
        });
    }
    if (seconds >= MINUTES_FROM) {
        return t('request.throttled_minutes', {
            minutes: String(Math.ceil(seconds / 60)),
        });
    }

    return t('request.throttled_seconds', {
        seconds: String(Math.max(5, Math.ceil(seconds / 5) * 5)),
    });
}

/** Tells that too many requests were sent, at most once in a few seconds. */
export function notifyThrottled(
    seconds: number | null = null,
    now: number = Date.now(),
    show: (message: string) => unknown = (message) => toast.error(message),
): boolean {
    if (now - lastShown < TOAST_GAP_MS) {
        return false;
    }
    lastShown = now;
    show(throttledText(seconds));

    return true;
}

/** The part of Inertia's `http` the watch hooks into: a visit or form that failed with a status. */
export interface ErrorSource {
    onError: (handler: (error: unknown) => void) => () => void;
}

type FailedResponse = {
    status?: number;
    headers?: Record<string, string>;
};

/** Tells a 429 of an Inertia visit, reload or form; returns the function that stops watching. */
export function watchThrottled(
    http: ErrorSource,
    show: (seconds: number | null) => unknown = (seconds) =>
        notifyThrottled(seconds),
): () => void {
    return http.onError((error) => {
        const response = (error as { response?: FailedResponse })?.response;
        if (isThrottled(response?.status)) {
            show(retryAfter(response?.headers));
        }
    });
}

/** The part of Inertia's `router` that `keepInertiaQuiet` uses. */
export interface HttpExceptionSource {
    on: (
        event: 'httpException',
        handler: (event: CustomEvent<{ response: FailedResponse }>) => void,
    ) => () => void;
}

/**
 * Inertia opens a modal window with the error page of the server (English, framework text) for an answer that is
 * not an Inertia page. For a 429 the toast says what there is to say: the window is cancelled.
 */
export function keepInertiaQuiet(router: HttpExceptionSource): () => void {
    return router.on('httpException', (event) => {
        if (isThrottled(event.detail?.response?.status)) {
            event.preventDefault();
        }
    });
}

/** For the tests: forgets the last toast. */
export function resetThrottledNotice(): void {
    lastShown = Number.NEGATIVE_INFINITY;
}
