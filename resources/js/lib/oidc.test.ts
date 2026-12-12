// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { oidcStartUrl, startOidc } from './oidc';

describe('startOidc', () => {
    it('posts a sign-in to the start of the provider', () => {
        const router = { post: vi.fn() };
        const done = vi.fn();
        startOidc(router, 'home', null, done);

        expect(router.post).toHaveBeenCalledWith(
            '/auth/oidc/home/start',
            { intent: 'sign_in' },
            expect.objectContaining({ preserveScroll: true }),
        );
        (router.post.mock.calls[0][2] as { onFinish: () => void }).onFinish();
        expect(done).toHaveBeenCalledOnce();
    });

    it('redeems the invitation whose token it is given', () => {
        const router = { post: vi.fn() };
        startOidc(router, 'firm-2', 'token-abc', () => {});

        expect(router.post.mock.calls[0][0]).toBe('/auth/oidc/firm-2/start');
        expect(router.post.mock.calls[0][1]).toEqual({
            intent: 'redeem',
            token: 'token-abc',
        });
    });

    it('treats an empty token as a sign-in', () => {
        const router = { post: vi.fn() };
        startOidc(router, 'home', '', () => {});
        expect(router.post.mock.calls[0][1]).toEqual({ intent: 'sign_in' });
    });
});

describe('oidcStartUrl', () => {
    it('refuses a slug outside the pattern instead of building a path from it', () => {
        expect(() => oidcStartUrl('../admin')).toThrow();
        expect(() => oidcStartUrl('Home')).toThrow();
        expect(() => oidcStartUrl('')).toThrow();
        expect(oidcStartUrl('a-1')).toBe('/auth/oidc/a-1/start');
    });
});
