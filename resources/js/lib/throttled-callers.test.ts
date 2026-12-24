// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { ServerError } from '@laravel/passkeys';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());

vi.mock('svelte-sonner', () => ({ toast: { error } }));

import { issueToken } from './api-tokens';
import {
    confirmWithCode,
    confirmWithPassword,
    confirmWithUpstream,
} from './confirmation';
import {
    pollPlexLink,
    startPlexLink,
    testConnection,
    testDraft,
} from './connections';
import { issueInvitation, revokeInvitation } from './invitations';
import {
    confirmTotp,
    removeTotp,
    resetFactor,
    startTotp,
    totpSetup,
} from './mfa';
import { explainPasskeyError } from './passkeys';
import {
    probeSatellite,
    registerSatellite,
    revokeSatellite,
} from './satellites';
import { resetThrottledNotice } from './throttled';

// One way for a 429 in the whole interface (ADR-0024): the answer of every flow that has a place of its own for a
// message says "too many requests" with the wait of Retry-After, once, and is no fault: not "wrong code", not
// "could not be reached", not "try again" with a second message from a toast on top.

const limited = (retryAfter = '40') =>
    vi.fn(
        async () =>
            new Response('{"message":"Too Many Attempts."}', {
                status: 429,
                headers: { 'Retry-After': retryAfter },
            }),
    );

const SECONDS = 'request.throttled_seconds';

beforeEach(() => {
    error.mockReset();
    resetThrottledNotice();
    vi.unstubAllGlobals();
});

describe('the confirmation dialog', () => {
    it('shows the rate limit with its wait, not the English text of the server and not a wrong code', async () => {
        for (const result of [
            await confirmWithCode('issue_token', '123456', limited()),
            await confirmWithPassword('issue_token', 'x', limited()),
            await confirmWithUpstream('issue_token', limited()),
        ]) {
            expect(result).toMatchObject({ ok: false, message: SECONDS });
        }
    });

    it('does not add a toast for the same refusal, also with the default client', async () => {
        vi.stubGlobal('fetch', limited('1200'));

        const result = await confirmWithCode('issue_token', '123456');

        expect(result).toMatchObject({
            ok: false,
            message: 'request.throttled_minutes',
        });
        expect(error).not.toHaveBeenCalled();
    });
});

describe('the second factors', () => {
    it('show the rate limit at the field of the step, with the wait', async () => {
        expect(await startTotp(false, limited())).toMatchObject({
            ok: false,
            message: SECONDS,
        });
        expect(await confirmTotp('123456', limited())).toMatchObject({
            ok: false,
            message: SECONDS,
        });
        expect(await removeTotp(limited())).toMatchObject({
            ok: false,
            message: SECONDS,
        });
    });

    it('answer the set-up of the app with the text, not with "no answer"', async () => {
        expect(await totpSetup(limited())).toEqual({ throttled: SECONDS });
    });

    it("reports the reset of another account's factors as the rate limit, not as a failure", async () => {
        expect(
            await resetFactor(7, { factor: 'all' }, false, limited()),
        ).toEqual({
            ok: false,
            reason: 'throttled',
            message: SECONDS,
        });
    });
});

describe('the passkey client', () => {
    it('names the rate limit of its own server answer, and keeps its text for other refusals', () => {
        expect(
            explainPasskeyError(
                new ServerError('Too Many Attempts.', 429),
                'example.org',
            ),
        ).toEqual({ code: 'throttled', message: 'request.throttled' });
        expect(
            explainPasskeyError(
                new ServerError('Not yours.', 422),
                'example.org',
            ),
        ).toEqual({ code: 'failed', message: 'Not yours.' });
    });
});

describe('the callers report no fault for a 429', () => {
    it('connections: the test, the draft, the plex pin, the look', async () => {
        expect(await testConnection('plex', limited())).toBe('throttled');
        expect(
            await testDraft(
                {
                    kind: 'plex',
                    slug: null,
                    base_url: 'https://plex.example.org',
                    api_key: null,
                    via_satellite_id: null,
                },
                limited(),
            ),
        ).toBe('throttled');
        expect(await startPlexLink('plex', limited())).toBe('throttled');
        expect(await pollPlexLink('plex', 1, limited())).toBe('throttled');
    });

    it('satellites: register, probe, revoke', async () => {
        expect(await registerSatellite('home', limited())).toEqual({
            ok: false,
            reason: 'throttled',
        });
        expect(await probeSatellite(1, limited())).toBe('throttled');
        expect(await revokeSatellite(1, limited())).toBe('throttled');
    });

    it('tokens and invitations: issue and revoke', async () => {
        expect(
            await issueToken(
                { name: 'x', permissions: [], expires_in_days: 30 } as never,
                limited(),
            ),
        ).toEqual({ ok: false, reason: 'throttled' });
        expect(await issueInvitation({} as never, limited())).toEqual({
            ok: false,
            reason: 'throttled',
        });
        expect(await revokeInvitation(1, limited())).toBe('throttled');
    });

    it('stay a fault for the answers that are one', async () => {
        const broken = vi.fn(async () => new Response('{}', { status: 500 }));

        expect(await testConnection('plex', broken)).toBeNull();
        expect(await startPlexLink('plex', broken)).toBeNull();
        expect(await pollPlexLink('plex', 1, broken)).toBe('failed');
        expect(await probeSatellite(1, broken)).toBe('failed');
        expect(await revokeInvitation(1, broken)).toBe('failed');
    });
});
