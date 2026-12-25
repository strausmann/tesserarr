// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import {
    challengeWithPasskey,
    freshRecoveryCodes,
    codesAsText,
    confirmTotp,
    isRecoveryCode,
    removeTotp,
    resetFactor,
    startTotp,
    totpSetup,
} from './mfa';

function answer(status: number, body: unknown = {}): typeof fetch {
    return vi.fn(
        async () => new Response(JSON.stringify(body), { status }),
    ) as unknown as typeof fetch;
}

function call(send: typeof fetch, n = 0): [string, RequestInit] {
    return (send as unknown as { mock: { calls: [string, RequestInit][] } })
        .mock.calls[n];
}

describe('startTotp', () => {
    it('posts to the enable route, with force only when it replaces the app', async () => {
        const send = answer(200);
        expect(await startTotp(false, send)).toEqual({ ok: true });
        expect(call(send)[0]).toBe('/user/two-factor-authentication');
        expect(call(send)[1].method).toBe('POST');
        expect(call(send)[1].body).toBe('{}');

        await startTotp(true, send);
        expect(call(send, 1)[1].body).toBe('{"force":true}');
    });

    it('passes the refusal of a missing confirmation on', async () => {
        const result = await startTotp(
            false,
            answer(403, {
                error: 'confirmation_required',
                message: 'Confirm first.',
            }),
        );
        expect(result).toEqual({
            ok: false,
            field: 'confirmation',
            message: 'Confirm first.',
        });
    });
});

describe('totpSetup', () => {
    it('reads the QR code and the key', async () => {
        const send = vi.fn(async (url: string) =>
            url.endsWith('qr-code')
                ? new Response(
                      JSON.stringify({ svg: '<svg/>', url: 'otpauth://' }),
                  )
                : new Response(JSON.stringify({ secretKey: 'ABCDEF' })),
        ) as unknown as typeof fetch;

        expect(await totpSetup(send)).toEqual({ qr: '<svg/>', key: 'ABCDEF' });
    });

    it('is null when either answer is refused or malformed', async () => {
        expect(await totpSetup(answer(403))).toBeNull();
        expect(await totpSetup(answer(200, { svg: 1 }))).toBeNull();
    });
});

describe('confirmTotp', () => {
    it('sends the code without spaces', async () => {
        const send = answer(200);
        expect(await confirmTotp('123 456', send)).toEqual({ ok: true });
        expect(call(send)[1].body).toBe('{"code":"123456"}');
    });

    it('returns the message of a wrong code', async () => {
        const result = await confirmTotp(
            '000000',
            answer(422, { errors: { code: ['Wrong code.'] } }),
        );
        expect(result).toEqual({
            ok: false,
            field: 'code',
            message: 'Wrong code.',
        });
    });

    it('copes with an answer that is no JSON', async () => {
        const send = vi.fn(
            async () => new Response('<html>', { status: 422 }),
        ) as unknown as typeof fetch;
        expect(await confirmTotp('000000', send)).toEqual({
            ok: false,
            field: 'code',
            message: '',
        });
    });

    it.each([
        [
            'no answer',
            async (): Promise<Response> => {
                throw new TypeError('offline');
            },
        ],
        [
            'a fault of the server',
            async () =>
                new Response('{"message":"Server Error"}', { status: 500 }),
        ],
    ])(
        'reads %s as a request that failed, not as a wrong code',
        async (_, f) => {
            const send = vi.fn(f) as unknown as typeof fetch;
            expect(await confirmTotp('000000', send)).toEqual({
                ok: false,
                field: 'code',
                // No translations in this test: the key.
                message: 'request.failed',
            });
        },
    );
});

describe('removeTotp', () => {
    it('deletes the app and reports the refusal of the last factor', async () => {
        const send = answer(200);
        expect(await removeTotp(send)).toEqual({ ok: true });
        expect(call(send)[1].method).toBe('DELETE');

        const refused = await removeTotp(
            answer(422, {
                error: 'last_second_factor',
                message: 'Set up another first.',
            }),
        );
        expect(refused).toEqual({
            ok: false,
            field: 'second_factor',
            message: 'Set up another first.',
        });
    });
});

describe('challengeWithPasskey', () => {
    it('uses the challenge routes and goes where the server says', async () => {
        const verify = vi.fn(async () => ({ redirect: '/users' }));
        expect(await challengeWithPasskey(verify as unknown as never)).toBe(
            '/users',
        );
        expect(verify).toHaveBeenCalledWith({
            routes: {
                options: '/mfa/challenge/passkey/options',
                submit: '/mfa/challenge/passkey',
            },
        });
    });

    it('goes home when the answer names no place', async () => {
        expect(
            await challengeWithPasskey((async () => ({})) as unknown as never),
        ).toBe('/');
    });
});

describe('isRecoveryCode', () => {
    it.each([
        ['abcde-fghjk', true],
        ['ABCDE-FGHJK', true],
        ['abcdefghjk', true],
        [' abcde - fghjk ', true],
        ['abcde-fghj', false],
        ['abcde-fghjl', false],
        ['abcde-fgh0k', false],
        ['', false],
    ])('%s → %s', (value, expected) => {
        expect(isRecoveryCode(value)).toBe(expected);
    });
});

describe('codesAsText', () => {
    it('writes one code per line under the heading', () => {
        expect(codesAsText(['a', 'b'], 'Codes')).toBe('Codes\n\na\nb\n');
    });
});

describe('resetFactor', () => {
    it('posts what to remove and returns the link once', async () => {
        const send = answer(201, {
            url: 'https://example.org/invite#x',
            mail: 'none',
        });
        expect(
            await resetFactor(7, { factor: 'passkey', passkey: 3 }, true, send),
        ).toEqual({
            ok: true,
            url: 'https://example.org/invite#x',
            mail: 'none',
        });
        expect(call(send)[0]).toBe('/api/v1/app/users/7/factors/reset');
        expect(JSON.parse(call(send)[1].body as string)).toEqual({
            factor: 'passkey',
            passkey: 3,
            send_mail: true,
        });
    });

    it('names the reason of a refusal, and failed for anything else', async () => {
        expect(
            await resetFactor(
                7,
                { factor: 'totp' },
                false,
                answer(403, { message: 'privilege_escalation' }),
            ),
        ).toEqual({ ok: false, reason: 'privilege_escalation' });
        expect(
            await resetFactor(
                7,
                { factor: 'all' },
                false,
                answer(404, { message: 'not_there' }),
            ),
        ).toEqual({ ok: false, reason: 'not_there' });
        expect(
            await resetFactor(
                7,
                { factor: 'all' },
                false,
                answer(422, { message: 'own_account' }),
            ),
        ).toEqual({ ok: false, reason: 'own_account' });
        expect(
            await resetFactor(
                7,
                { factor: 'all' },
                false,
                answer(500, { message: 'boom' }),
            ),
        ).toEqual({ ok: false, reason: 'failed' });
        const html = vi.fn(
            async () => new Response('<html>', { status: 502 }),
        ) as unknown as typeof fetch;
        expect(await resetFactor(7, { factor: 'all' }, false, html)).toEqual({
            ok: false,
            reason: 'failed',
        });
        expect(
            await resetFactor(
                7,
                { factor: 'all' },
                false,
                answer(201, { url: 'https://example.org', mail: 1 }),
            ),
        ).toEqual({ ok: true, url: 'https://example.org', mail: 'none' });
    });
});

describe('freshRecoveryCodes', () => {
    it('reads the codes once and keeps only strings', async () => {
        const send = answer(200, { codes: ['abcde-fghjk', 3] });
        expect(await freshRecoveryCodes(send)).toEqual(['abcde-fghjk']);
        expect(call(send)[0]).toBe('/account/recovery-codes/fresh');
    });

    it('is null when none wait', async () => {
        expect(
            await freshRecoveryCodes(answer(200, { codes: null })),
        ).toBeNull();
    });

    it('tells a failure apart from "none": no answer, a refusal, no JSON', async () => {
        expect(await freshRecoveryCodes(answer(403, { codes: ['x'] }))).toBe(
            'failed',
        );
        const html = vi.fn(
            async () => new Response('<html>', { status: 200 }),
        ) as unknown as typeof fetch;
        expect(await freshRecoveryCodes(html)).toBe('failed');
        const offline = vi.fn(async () => {
            throw new TypeError('offline');
        }) as unknown as typeof fetch;
        expect(await freshRecoveryCodes(offline)).toBe('failed');
    });
});
