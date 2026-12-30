// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, describe, expect, it, vi } from 'vitest';
import { inlineFetch } from './app-api';
import { door } from './door';
import { appFetch } from './updates.svelte';

const answer = (status: number, body: string): void => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(body, { status })),
    );
};

const required = (next: string): string =>
    JSON.stringify({ error: 'mfa_required', next });

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('a 403 mfa_required on an open page', () => {
    const open = () =>
        vi.spyOn(door, 'open').mockImplementation(() => undefined);

    it.each(['challenge', 'enroll'])(
        'leads to /mfa/%s, for appFetch and inlineFetch, and hands the answer on unread',
        async (next) => {
            const go = open();
            answer(403, required(next));

            const first = await appFetch('/api/v1/app/anything');
            await inlineFetch('/confirmation/add_passkey');

            expect(go.mock.calls).toEqual([[`/mfa/${next}`], [`/mfa/${next}`]]);
            expect(await first.json()).toEqual({ error: 'mfa_required', next });
        },
    );

    it.each([
        ['another 403', 403, '{"error":"forbidden"}'],
        ['a 403 that is no JSON', 403, '<html></html>'],
        ['an unknown next step', 403, required('../elsewhere')],
        ['another status', 401, required('challenge')],
    ])('stays where it is on %s', async (_name, status, body) => {
        const go = open();
        answer(status, body);

        await appFetch('/api/v1/app/anything');

        expect(go).not.toHaveBeenCalled();
    });

    it.each(['/mfa/challenge', '/invite', '/email/confirm'])(
        'never leaves %s',
        async (path) => {
            const go = open();
            vi.spyOn(door, 'path').mockReturnValue(path);
            answer(403, required('challenge'));

            await appFetch('/broadcasting/auth');

            expect(go).not.toHaveBeenCalled();
        },
    );
});
