// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { PLEX_START_URL, plexNeedsProof, startPlex } from './plex';

describe('startPlex', () => {
    it('posts a sign-in to the start of the Plex sign-in', () => {
        const router = { post: vi.fn() };
        const done = vi.fn();
        startPlex(router, null, done);

        expect(router.post).toHaveBeenCalledWith(
            PLEX_START_URL,
            { intent: 'sign_in' },
            expect.objectContaining({ preserveScroll: true }),
        );
        (router.post.mock.calls[0][2] as { onFinish: () => void }).onFinish();
        expect(done).toHaveBeenCalledOnce();
    });

    it('treats an empty token as a plain sign-in', () => {
        const router = { post: vi.fn() };
        startPlex(router, '', () => {});

        expect(router.post.mock.calls[0][1]).toEqual({ intent: 'sign_in' });
    });

    it('redeems the invitation whose token it is given', () => {
        const router = { post: vi.fn() };
        startPlex(router, 'token-abc', () => {});

        expect(router.post.mock.calls[0][0]).toBe('/auth/plex/start');
        expect(router.post.mock.calls[0][1]).toEqual({
            intent: 'redeem',
            token: 'token-abc',
        });
    });
});

describe('plexNeedsProof', () => {
    const off = {
        enabled: false,
        mfa_trust: 'require_own',
        options: ['require_own', 'trust'],
    };
    const on = { ...off, enabled: true };

    it('asks for a proof when Plex is switched on', () => {
        expect(
            plexNeedsProof(off, { enabled: true, mfa_trust: 'require_own' }),
        ).toBe(true);
    });

    it('asks for a proof when the trust changes, in either direction', () => {
        expect(plexNeedsProof(on, { enabled: true, mfa_trust: 'trust' })).toBe(
            true,
        );
        expect(
            plexNeedsProof(
                { ...on, mfa_trust: 'trust' },
                { enabled: true, mfa_trust: 'require_own' },
            ),
        ).toBe(true);
    });

    it('asks for none when Plex is switched off or nothing changes', () => {
        expect(
            plexNeedsProof(on, { enabled: false, mfa_trust: 'require_own' }),
        ).toBe(false);
        expect(
            plexNeedsProof(on, { enabled: true, mfa_trust: 'require_own' }),
        ).toBe(false);
    });
});
