// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { bytesText } from './backups';
import type { PlexPin, TestAnswer } from './connections';
import {
    errorKey,
    pollPlexLink,
    shapeOf,
    slugFrom,
    startPlexLink,
    testConnection,
} from './connections';

const answer = (status: number, body: unknown = {}) =>
    vi.fn(
        async () =>
            new Response(JSON.stringify(body), {
                status,
                headers: { 'Content-Type': 'application/json' },
            }),
    ) as unknown as typeof fetch;

describe('slugFrom', () => {
    it('makes a short name from a display name', () => {
        expect(slugFrom('Sonarr 4K')).toBe('sonarr-4k');
        expect(slugFrom('  Küche & Keller!! ')).toBe('kuche-keller');
        expect(slugFrom('---')).toBe('');
        expect(slugFrom('a'.repeat(100))).toHaveLength(60);
    });
});

describe('shapeOf', () => {
    it('gives every state its own shape, never colour alone', () => {
        expect(shapeOf('ok')).toBe('ok');
        expect(shapeOf('unauthorized')).toBe('bad');
        expect(shapeOf('unreachable')).toBe('bad');
        expect(shapeOf('unexpected')).toBe('warn');
        expect(shapeOf('unchecked')).toBe('none');
    });
});

describe('errorKey', () => {
    it('asks for a new Plex sign-in when the server says so', () => {
        expect(
            errorKey({
                state: 'unauthorized',
                error_class: 'reauth_required',
                reauth_required: true,
            }),
        ).toBe('connections.error.reauth_required');
    });

    it('names the error class, or the state without one', () => {
        expect(
            errorKey({
                state: 'unreachable',
                error_class: 'timeout',
                reauth_required: false,
            }),
        ).toBe('connections.error.timeout');
        expect(
            errorKey({
                state: 'unexpected',
                error_class: null,
                reauth_required: false,
            }),
        ).toBe('connections.error.unexpected');
    });
});

describe('the session API', () => {
    it('tests a connection by its slug and returns the answer', async () => {
        const send = answer(200, {
            state: 'ok',
            version: '4.0.0',
            latency_ms: 12,
            error_class: null,
            reauth_required: false,
            checked_at: null,
        });
        expect(
            ((await testConnection('sonarr-4k', send)) as TestAnswer | null)
                ?.version,
        ).toBe('4.0.0');
        expect(vi.mocked(send).mock.calls[0][0]).toBe(
            '/api/v1/app/connections/sonarr-4k/test',
        );
    });

    it('answers null instead of throwing when the call fails', async () => {
        expect(await testConnection('x', answer(500))).toBeNull();
        expect(
            await testConnection(
                'x',
                vi.fn(async () =>
                    Promise.reject(new Error('net')),
                ) as unknown as typeof fetch,
            ),
        ).toBeNull();
    });

    it('starts a Plex sign-in and polls it', async () => {
        expect(
            (
                (await startPlexLink(
                    'plex-a',
                    answer(200, {
                        pin_id: 7,
                        auth_url: 'https://app.plex.tv/auth',
                        expires_in: 900,
                    }),
                )) as PlexPin | null
            )?.pin_id,
        ).toBe(7);
        expect(await startPlexLink('plex-a', answer(502))).toBeNull();
        expect(
            await pollPlexLink('plex-a', 7, answer(200, { linked: false })),
        ).toEqual({ linked: false });
        expect(await pollPlexLink('plex-a', 7, answer(409))).toBe('refused');
        expect(
            await pollPlexLink(
                'plex-a',
                7,
                answer(422, { error: 'server_not_in_account' }),
            ),
        ).toBe('wrong_server');
        expect(
            await pollPlexLink(
                'plex-a',
                7,
                answer(422, { error: 'server_not_owned' }),
            ),
        ).toBe('not_owned');
        // A 422 with another reason (or none) is not "wrong server".
        expect(
            await pollPlexLink(
                'plex-a',
                7,
                answer(422, { error: 'https_required' }),
            ),
        ).toBe('failed');
        expect(await pollPlexLink('plex-a', 7, answer(422))).toBe('failed');
        expect(await pollPlexLink('plex-a', 7, answer(502))).toBe('failed');
    });
});

describe('bytesText', () => {
    it('writes decimal units in the given language', () => {
        expect(bytesText(0, 'en')).toBe('0 B');
        expect(bytesText(3_200_000, 'en')).toBe('3.2 MB');
        expect(bytesText(3_200_000, 'de')).toBe('3,2 MB');
    });
});
