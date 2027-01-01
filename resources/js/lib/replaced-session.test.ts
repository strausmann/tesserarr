// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { HttpClient } from '@inertiajs/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    COOKIE_WAIT_MS,
    retryingClient,
    retryingFetch,
    watchReplaced,
} from './replaced-session';
import { appFetch, UpdateNotice } from './updates.svelte';

const said = vi.hoisted(() => vi.fn());
vi.mock('svelte-sonner', () => ({ toast: { error: said } }));

const refused = () =>
    new Response('{"error":"session_replaced"}', {
        status: 409,
        headers: { 'X-Tesserarr-Session': 'replaced' },
    });

const setToken = (value: string) => {
    document.cookie = `XSRF-TOKEN=${value}`;
};

beforeEach(() => {
    vi.useFakeTimers();
    setToken('old');
});

afterEach(() => {
    vi.useRealTimers();
});

describe('retryingFetch', () => {
    it('repeats a refused request once, with the token of the new cookie', async () => {
        const send = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(refused())
            .mockResolvedValueOnce(new Response('ok'));
        const answer = retryingFetch(send)('/api', {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': 'old', Accept: 'application/json' },
            body: '{"name":"a"}',
        });
        await vi.advanceTimersByTimeAsync(0);
        expect(send).toHaveBeenCalledTimes(1);

        setToken('new');
        await vi.advanceTimersByTimeAsync(60);

        expect((await answer).status).toBe(200);
        const [, init] = send.mock.calls[1];
        const headers = new Headers(init?.headers);
        expect(headers.get('X-XSRF-TOKEN')).toBe('new');
        expect(headers.get('Accept')).toBe('application/json');
        expect(init?.body).toBe('{"name":"a"}');
    });

    it('repeats after a short while when the token stays, and hands on a second refusal', async () => {
        const send = vi
            .fn<typeof fetch>()
            .mockImplementation(async () => refused());
        const answer = retryingFetch(send)('/api');
        await vi.advanceTimersByTimeAsync(COOKIE_WAIT_MS + 60);

        expect((await answer).status).toBe(409);
        expect(send).toHaveBeenCalledTimes(2);
    });

    it('leaves every other answer alone, also another 409', async () => {
        const send = vi
            .fn<typeof fetch>()
            .mockResolvedValue(new Response('busy', { status: 409 }));

        expect((await retryingFetch(send)('/api')).status).toBe(409);
        expect(send).toHaveBeenCalledTimes(1);
    });
});

describe('retryingClient', () => {
    const failure = {
        response: {
            status: 409,
            headers: { 'x-tesserarr-session': 'replaced' },
        },
    };

    it('repeats a refused read once', async () => {
        const request = vi
            .fn()
            .mockRejectedValueOnce(failure)
            .mockResolvedValueOnce({ status: 200 });
        const answer = retryingClient({ request } as HttpClient).request({
            method: 'get',
            url: '/dashboard',
        });
        await vi.advanceTimersByTimeAsync(COOKIE_WAIT_MS + 60);

        expect(await answer).toEqual({ status: 200 });
        expect(request).toHaveBeenCalledTimes(2);
    });

    it('does not repeat a write or another error', async () => {
        const request = vi.fn().mockRejectedValue(failure);
        const client = retryingClient({ request } as HttpClient);

        await expect(
            client.request({ method: 'post', url: '/x' }),
        ).rejects.toBe(failure);
        request.mockRejectedValue(new Error('offline'));
        await expect(
            client.request({ method: 'get', url: '/x' }),
        ).rejects.toThrow('offline');
        expect(request).toHaveBeenCalledTimes(2);
    });
});

describe('watchReplaced', () => {
    it('keeps the error window closed for this refusal only', () => {
        let handler: (
            event: CustomEvent<{ response: unknown }>,
        ) => void = () => {};
        watchReplaced({
            on: (_, given) => {
                handler = given;

                return () => {};
            },
        });
        const event = (response: unknown) =>
            new CustomEvent('httpException', {
                detail: { response },
                cancelable: true,
            });
        const ours = event({
            status: 409,
            headers: { 'x-tesserarr-session': 'replaced' },
        });
        const other = event({ status: 409, headers: {} });
        handler(ours);
        handler(other);

        expect(ours.defaultPrevented).toBe(true);
        expect(other.defaultPrevented).toBe(false);
    });
});

describe('appFetch', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        said.mockReset();
    });

    const call = (method: string | undefined, notify = true) => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockImplementation(async () => refused()),
        );

        return appFetch(
            '/api',
            method ? { method } : undefined,
            new UpdateNotice(),
            notify,
        );
    };

    it('says that an action did nothing, and leaves the answer to the caller', async () => {
        expect((await call('POST')).status).toBe(409);
        expect(said).toHaveBeenCalledOnce();
    });

    it.each([
        [413, '{}'],
        [400, '{"error":"json_too_complex"}'],
    ])(
        'says a size refusal of the repeated request once (%i)',
        async (status, body) => {
            const send = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(refused())
                .mockResolvedValueOnce(new Response(body, { status }));
            vi.stubGlobal('fetch', retryingFetch(send));
            const sent = new FormData();
            sent.set('name', 'a');

            const answer = appFetch(
                '/api',
                { method: 'POST', body: sent },
                new UpdateNotice(),
            );
            await vi.advanceTimersByTimeAsync(COOKIE_WAIT_MS + 60);

            // The caller can still read what the server said.
            expect(await (await answer).text()).toBe(body);
            expect(said).toHaveBeenCalledOnce();
            expect(said.mock.calls[0][1]).toEqual({ id: 'request-refused' });
            expect(send.mock.calls[1][1]?.body).toBe(sent);
        },
    );

    it('stays quiet for a read and for a caller with a message of its own', async () => {
        await call(undefined);
        await call('GET');
        await call('POST', false);

        expect(said).not.toHaveBeenCalled();
    });
});
