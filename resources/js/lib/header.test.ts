// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import {
    HEADER_ENTER_URL,
    HEADER_INVITATION_URL,
    handOverInvitation,
    headerNeedsProof,
} from './header';
import type { HeaderSettings } from './header';

describe('handOverInvitation', () => {
    it('posts the token in the body, never in the address', () => {
        const router = { post: vi.fn() };
        const done = vi.fn();
        handOverInvitation(router, 'token-abc', done);

        expect(router.post).toHaveBeenCalledWith(
            HEADER_INVITATION_URL,
            { token: 'token-abc' },
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(router.post.mock.calls[0][0]).not.toContain('token-abc');
        (router.post.mock.calls[0][2] as { onFinish: () => void }).onFinish();
        expect(done).toHaveBeenCalledOnce();
    });

    it('names the entry the proxy passes through', () => {
        expect(HEADER_ENTER_URL).toBe('/auth/header');
    });
});

describe('headerNeedsProof', () => {
    const off: HeaderSettings = {
        enabled: false,
        mfa_trust: 'require_own',
        options: ['require_own', 'trust'],
        configured: true,
        portal: 'Pangolin',
        subject_header: 'Remote-User-Id',
        name_header: 'Remote-Name',
        email_header: 'Remote-Email',
        secret_header: 'X-Tesserarr-Header-Auth',
        proxies: ['192.0.2.0/24'],
        stable: true,
    };
    const on = { ...off, enabled: true };

    it('asks for a proof when the method is switched on', () => {
        expect(
            headerNeedsProof(off, { enabled: true, mfa_trust: 'require_own' }),
        ).toBe(true);
    });

    it('asks for a proof when the trust changes, in either direction', () => {
        expect(
            headerNeedsProof(on, { enabled: true, mfa_trust: 'trust' }),
        ).toBe(true);
        expect(
            headerNeedsProof(
                { ...on, mfa_trust: 'trust' },
                { enabled: true, mfa_trust: 'require_own' },
            ),
        ).toBe(true);
    });

    it('asks for none when the method is switched off or nothing changes', () => {
        expect(
            headerNeedsProof(on, { enabled: false, mfa_trust: 'require_own' }),
        ).toBe(false);
        expect(
            headerNeedsProof(on, { enabled: true, mfa_trust: 'require_own' }),
        ).toBe(false);
    });
});
