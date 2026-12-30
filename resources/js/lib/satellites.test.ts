// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import {
    ago,
    composeFor,
    kindOf,
    probeSatellite,
    registerSatellite,
    revokeSatellite,
} from './satellites';

const reply = (status: number, body: unknown = {}) =>
    vi.fn(
        async () =>
            new Response(status === 204 ? null : JSON.stringify(body), {
                status,
            }),
    );

describe('registerSatellite', () => {
    it('hands back the token of a registered satellite', async () => {
        const send = reply(201, {
            satellite: { id: 3, name: 'Garage' },
            plain_text: '3|tsr_x',
        });
        const result = await registerSatellite('Garage', send);

        expect(result).toEqual({
            ok: true,
            satellite: { id: 3, name: 'Garage' },
            plainText: '3|tsr_x',
        });
        const [url, init] = send.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe('/api/v1/app/satellites');
        expect(init.method).toBe('POST');
        expect(JSON.parse(init.body as string)).toEqual({ name: 'Garage' });
    });

    it('names the field a refusal is about', async () => {
        const result = await registerSatellite(
            '',
            reply(422, { errors: { name: ['taken'] } }),
        );

        expect(result).toEqual({
            ok: false,
            reason: 'validation',
            errors: { name: 'taken' },
        });
    });

    it.each([
        [403, { error: 'confirmation_required' }, 'confirmation'],
        [401, {}, 'signed_out'],
        [429, { message: 'Too Many Attempts.' }, 'throttled'],
        [500, {}, 'failed'],
    ])('maps %i to %s', async (status, body, reason) => {
        expect(await registerSatellite('x', reply(status, body))).toEqual({
            ok: false,
            reason,
        });
    });

    it('does not throw when the network is down', async () => {
        const send = vi.fn(async () => {
            throw new TypeError('offline');
        });

        expect(await registerSatellite('x', send)).toEqual({
            ok: false,
            reason: 'failed',
        });
    });

    it('does not take an answer without a token for a success', async () => {
        expect(
            await registerSatellite('x', reply(201, { satellite: {} })),
        ).toEqual({ ok: false, reason: 'failed' });
    });
});

describe('probeSatellite and revokeSatellite', () => {
    it('tells sent, revoked and failed apart', async () => {
        expect(await probeSatellite(1, reply(202))).toBe('sent');
        expect(await probeSatellite(1, reply(409))).toBe('revoked');
        expect(await probeSatellite(1, reply(500))).toBe('failed');
        expect(
            await probeSatellite(
                1,
                vi.fn(async () => Promise.reject(new Error('x'))),
            ),
        ).toBe('failed');
    });

    it('treats a satellite that is gone as revoked', async () => {
        const send = reply(204);
        expect(await revokeSatellite(4, send)).toBe(true);
        expect(
            (send.mock.calls[0] as unknown as [string, RequestInit])[0],
        ).toBe('/api/v1/app/satellites/4');
        expect(
            (send.mock.calls[0] as unknown as [string, RequestInit])[1].method,
        ).toBe('DELETE');
        expect(await revokeSatellite(4, reply(404))).toBe(true);
        expect(await revokeSatellite(4, reply(500))).toBe(false);
        expect(
            await revokeSatellite(
                4,
                vi.fn(async () => Promise.reject(new Error('x'))),
            ),
        ).toBe(false);
    });
});

describe('kindOf', () => {
    it('gives every state its own kind, so a shape can tell them apart', () => {
        expect(
            (['online', 'stale', 'offline', 'revoked', 'waiting'] as const).map(
                kindOf,
            ),
        ).toEqual(['ok', 'warn', 'bad', 'none', 'none']);
    });
});

describe('ago', () => {
    const now = new Date('2026-12-10T12:00:00Z');

    it('counts back in the largest whole unit', () => {
        expect(ago('2026-12-10T11:59:57Z', now, 'en')).toBe('3s ago');
        expect(ago('2026-12-10T11:56:00Z', now, 'en')).toBe('4m ago');
        expect(ago('2026-12-10T09:00:00Z', now, 'en')).toBe('3h ago');
        expect(ago('2026-12-07T12:00:00Z', now, 'en')).toBe('3d ago');
    });

    it('speaks German and never looks into the future', () => {
        expect(ago('2026-12-10T11:56:00Z', now, 'de')).toMatch(/^vor 4/);
        expect(ago('2026-12-10T12:00:30Z', now, 'en')).toBe('0s ago');
    });

    it('answers a dash for no time', () => {
        expect(ago(null, now, 'en')).toBe('–');
    });
});

describe('composeFor', () => {
    const text = composeFor({
        centralUrl: 'https://tesserarr.example.org',
        version: '0.1.0',
        roots: 'media=/media',
    });

    it('points the satellite at the central instance and reads the token from a file', () => {
        expect(text).toContain(
            'TESSERARR_CENTRAL_URL: https://tesserarr.example.org',
        );
        expect(text).toContain(
            'TESSERARR_SATELLITE_TOKEN_FILE: /run/secrets/tesserarr_satellite_token',
        );
        expect(text).toContain('image: docker.io/bstrausmann/tesserarr:0.1.0');
        expect(text).toContain('/srv/media:/media:ro');
    });

    it('gives the satellite no capability, no new privileges and a read-only image', () => {
        expect(text).toContain(
            '    security_opt:\n      - no-new-privileges:true\n    cap_drop:\n      - ALL\n    read_only: true\n    tmpfs:\n      - /tmp\n',
        );
    });

    it('has no token of its own, so copying it leaks nothing', () => {
        expect(text).not.toMatch(/tsr_/);
        expect(text).not.toMatch(/TESSERARR_SATELLITE_TOKEN:/);
    });
});
