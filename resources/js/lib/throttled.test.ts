// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { router } from '@inertiajs/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());

vi.mock('svelte-sonner', () => ({ toast: { error } }));

import { inlineFetch } from './app-api';
import {
    isThrottled,
    isThrottledError,
    keepInertiaQuiet,
    notifyThrottled,
    resetThrottledNotice,
    retryAfter,
    throttledText,
    watchThrottled,
} from './throttled';
import { appFetch } from './updates.svelte';

beforeEach(() => {
    error.mockReset();
    resetThrottledNotice();
    vi.unstubAllGlobals();
});

describe('isThrottled', () => {
    it('is the status 429 and nothing else', () => {
        expect(isThrottled(429)).toBe(true);
        for (const status of [200, 401, 403, 409, 422, 500, 503, undefined]) {
            expect(isThrottled(status)).toBe(false);
        }
    });

    it('reads the status of a failure a request helper threw', () => {
        expect(isThrottledError({ status: 429 })).toBe(true);
        expect(isThrottledError({ status: 500 })).toBe(false);
        expect(isThrottledError(new Error('x'))).toBe(false);
        expect(isThrottledError(null)).toBe(false);
    });
});

describe('retryAfter', () => {
    it('reads whole seconds from Headers and from the plain object of Inertia, and nothing else', () => {
        expect(retryAfter(new Headers({ 'Retry-After': '40' }))).toBe(40);
        expect(retryAfter({ 'retry-after': ' 1200 ' })).toBe(1200);
        expect(retryAfter({ 'Retry-After': '40' })).toBe(40);
        for (const bad of [
            new Headers(),
            { 'retry-after': 'Wed, 21 Oct 2026 07:28:00 GMT' },
            { 'retry-after': '-5' },
            { 'retry-after': '4.5' },
            undefined,
            null,
        ]) {
            expect(retryAfter(bad)).toBeNull();
        }
    });
});

describe('throttledText', () => {
    it('names the wait as the server gave it: seconds rounded up to five, minutes from ninety seconds, neutral without', () => {
        expect(throttledText(null)).toBe('request.throttled');
        expect(throttledText(0)).toBe('request.throttled');
        expect(throttledText(38)).toBe('request.throttled_seconds');
        expect(throttledText(89)).toBe('request.throttled_seconds');
        expect(throttledText(90)).toBe('request.throttled_minutes');
        expect(throttledText(1200)).toBe('request.throttled_minutes');
        expect(throttledText(5399)).toBe('request.throttled_minutes');
        // From ninety minutes it is hours; from a day, and for a value that makes no sense, it is not said at all.
        expect(throttledText(5400)).toBe('request.throttled_hours');
        expect(throttledText(86399)).toBe('request.throttled_hours');
        expect(throttledText(86400)).toBe('request.throttled');
        expect(throttledText(9_999_999)).toBe('request.throttled');
    });
});

describe('notifyThrottled', () => {
    it('shows the message once for a burst and again after a pause', () => {
        const show = vi.fn();

        expect(notifyThrottled(null, 1_000, show)).toBe(true);
        expect(notifyThrottled(null, 2_000, show)).toBe(false);
        expect(notifyThrottled(null, 5_001, show)).toBe(true);
        expect(show).toHaveBeenCalledTimes(2);
        expect(show).toHaveBeenCalledWith('request.throttled');
    });

    it('names the wait', () => {
        const show = vi.fn();

        notifyThrottled(40, 1_000, show);

        expect(show).toHaveBeenCalledWith('request.throttled_seconds');
    });
});

describe('watchThrottled', () => {
    function source() {
        let handler: (error: unknown) => void = () => undefined;

        return {
            http: {
                onError: (next: (error: unknown) => void) => {
                    handler = next;

                    return () => undefined;
                },
            },
            fail: (
                status: number | undefined,
                headers?: Record<string, string>,
            ) =>
                handler(
                    status === undefined
                        ? {}
                        : { response: { status, headers } },
                ),
        };
    }

    it('tells a 429 of a visit with its wait, and only a 429', () => {
        const show = vi.fn();
        const { http, fail } = source();
        watchThrottled(http, show);

        fail(500);
        fail(422);
        fail(undefined);
        expect(show).not.toHaveBeenCalled();

        fail(429, { 'retry-after': '1200' });
        expect(show).toHaveBeenCalledExactlyOnceWith(1200);
    });
});

describe('keepInertiaQuiet', () => {
    function httpException(status: number): Event {
        const event = new CustomEvent('inertia:httpException', {
            cancelable: true,
            detail: { response: { status } },
        });
        document.dispatchEvent(event);

        return event;
    }

    it('cancels the modal window of Inertia for a 429 and for nothing else (the real router)', () => {
        const stop = keepInertiaQuiet(router);

        expect(httpException(429).defaultPrevented).toBe(true);
        expect(httpException(500).defaultPrevented).toBe(false);
        expect(httpException(404).defaultPrevented).toBe(false);

        stop();
        expect(httpException(429).defaultPrevented).toBe(false);
    });
});

describe('appFetch', () => {
    function answer(status: number, headers: Record<string, string> = {}) {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status, headers })),
        );
    }

    it('tells a 429 of the session API as the rate limit, and hands the answer on unchanged', async () => {
        answer(429, { 'Retry-After': '40' });

        const response = await appFetch('/api/v1/app/anything');

        expect(response.status).toBe(429);
        expect(error).toHaveBeenCalledExactlyOnceWith(
            'request.throttled_seconds',
        );
    });

    it('stays silent for the faults that are not a rate limit', async () => {
        for (const status of [200, 403, 422, 500, 503]) {
            answer(status);
            await appFetch('/api/v1/app/anything');
        }

        expect(error).not.toHaveBeenCalled();
    });

    it('leaves the message to a flow that shows it in a place of its own (inlineFetch): one message, not two', async () => {
        answer(429);

        const response = await inlineFetch('/confirmation/issue_token/totp');

        expect(response.status).toBe(429);
        expect(error).not.toHaveBeenCalled();
    });
});
