// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());

vi.mock('svelte-sonner', () => ({ toast: { error } }));

import {
    isThrottled,
    notifyThrottled,
    resetThrottledNotice,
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
});

describe('notifyThrottled', () => {
    it('shows the message once for a burst and again after a pause', () => {
        const show = vi.fn();

        expect(notifyThrottled(1_000, show)).toBe(true);
        expect(notifyThrottled(2_000, show)).toBe(false);
        expect(notifyThrottled(5_001, show)).toBe(true);
        expect(show).toHaveBeenCalledTimes(2);
        expect(show).toHaveBeenCalledWith('request.throttled');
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
            fail: (status: number | undefined) =>
                handler(status === undefined ? {} : { response: { status } }),
        };
    }

    it('tells a 429 of a visit, and only a 429', () => {
        const show = vi.fn();
        const { http, fail } = source();
        watchThrottled(http, show);

        fail(500);
        fail(422);
        fail(undefined);
        expect(show).not.toHaveBeenCalled();

        fail(429);
        expect(show).toHaveBeenCalledTimes(1);
    });
});

describe('appFetch', () => {
    function answer(status: number) {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status })),
        );
    }

    it('tells a 429 of the session API as the rate limit, and hands the answer on unchanged', async () => {
        answer(429);

        const response = await appFetch('/api/v1/app/anything');

        expect(response.status).toBe(429);
        expect(error).toHaveBeenCalledWith('request.throttled');
    });

    it('stays silent for the faults that are not a rate limit', async () => {
        for (const status of [200, 403, 422, 500, 503]) {
            answer(status);
            await appFetch('/api/v1/app/anything');
        }

        expect(error).not.toHaveBeenCalled();
    });
});
