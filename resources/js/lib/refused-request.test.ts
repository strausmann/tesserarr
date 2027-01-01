// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { router } from '@inertiajs/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());

vi.mock('svelte-sonner', () => ({ toast: { error } }));

import { issueInvitation, issueRequest } from './invitations';
import { refusalReason, sayRefused } from './refused-request';
import { appFetch } from './updates.svelte';

beforeEach(() => {
    error.mockReset();
    vi.unstubAllGlobals();
});

function answer(status: number, body: unknown) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(JSON.stringify(body), { status })),
    );
}

function httpException(status: number, data = ''): Event {
    const event = new CustomEvent('inertia:httpException', {
        cancelable: true,
        detail: { response: { status, data } },
    });
    document.dispatchEvent(event);

    return event;
}

describe('sayRefused', () => {
    it('says a refusal of size, shape or address with a toast, in place of the window of Inertia (the real router)', () => {
        const stop = sayRefused(router);

        for (const [status, text] of [
            [413, 'request.too_large'],
            [415, 'request.not_accepted'],
            [411, 'request.not_accepted'],
            [414, 'request.address_too_long'],
        ] as const) {
            error.mockReset();
            expect(httpException(status).defaultPrevented).toBe(true);
            expect(error).toHaveBeenCalledExactlyOnceWith(text, {
                id: 'request-refused',
            });
        }

        stop();
        expect(httpException(413).defaultPrevented).toBe(false);
    });

    it('leaves every other answer to Inertia', () => {
        const stop = sayRefused(router);

        for (const status of [400, 403, 404, 429, 500]) {
            expect(httpException(status).defaultPrevented).toBe(false);
        }
        expect(error).not.toHaveBeenCalled();

        stop();
    });
});

describe('refusalReason', () => {
    it('is a 400 only for a body with too many entries, as text or parsed', () => {
        const complex = { error: 'json_too_complex' };
        expect(refusalReason(400, complex)).toBe('request.too_large');
        expect(refusalReason(400, JSON.stringify(complex))).toBe(
            'request.too_large',
        );
        for (const other of [{ error: 'invalid_json' }, '<html>', null]) {
            expect(refusalReason(400, other)).toBeNull();
        }
    });

    it('cancels the window of Inertia for that 400 too', () => {
        const stop = sayRefused(router);

        expect(
            httpException(400, '{"error":"json_too_complex"}').defaultPrevented,
        ).toBe(true);
        stop();
    });
});

describe('appFetch', () => {
    it('says a refusal of size or shape, also for a flow with its own place for messages, and leaves the answer unread', async () => {
        for (const [status, body] of [
            [413, { error: 'payload_too_large' }],
            [400, { error: 'json_too_complex' }],
        ] as const) {
            error.mockReset();
            answer(status, body);

            const response = await appFetch('/x', {}, undefined, false);

            expect(error).toHaveBeenCalledExactlyOnceWith('request.too_large', {
                id: 'request-refused',
            });
            expect(await response.json()).toEqual(body);
        }
    });

    it('says nothing for other answers', async () => {
        for (const status of [200, 400, 403, 422, 500]) {
            answer(status, { error: 'invalid_json' });
            await appFetch('/x');
        }

        expect(error).not.toHaveBeenCalled();
    });
});

describe('issueInvitation', () => {
    it('reports a refused request as such and not as a fault to try again', async () => {
        answer(413, { error: 'payload_too_large' });

        const result = await issueInvitation(issueRequest('1', ''));

        expect(result).toEqual({ ok: false, reason: 'refused' });
        expect(error).toHaveBeenCalledExactlyOnceWith('request.too_large', {
            id: 'request-refused',
        });
    });
});
