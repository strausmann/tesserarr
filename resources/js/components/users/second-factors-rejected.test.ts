// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: SecondFactors } = await import('./SecondFactors.svelte');

let app: ReturnType<typeof mount> | undefined;

const factors = {
    required: false,
    everybody: false,
    totp_at: '2026-11-12T10:00:00Z',
    passkeys: [],
    recovery: { remaining: 9, exists: true, total: 10 },
};

function render(props: Record<string, unknown>): void {
    inertia.page.props = { translations: {} };
    app = mount(SecondFactors as Component<Record<string, unknown>>, {
        target: document.body,
        props: { userId: 7, name: 'Sam', canReset: true, ...props },
    });
    flushSync();
}

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    document.body.innerHTML = '';
});

describe('a recovery thrown away, on the second factors of an account', () => {
    it('says when, and to reset the factor before a new link', () => {
        render({ mfa: factors, rejectedAt: '2026-12-30T10:00:00Z' });

        expect(document.body.textContent).toContain(
            'users.mfa.recovery_rejected',
        );
    });

    it.each([
        ['where none was thrown away', factors, null],
        [
            'where no factor is left to reset',
            { ...factors, totp_at: null },
            '2026-12-30T10:00:00Z',
        ],
    ])('says nothing %s', (_, mfa, rejectedAt) => {
        render({ mfa, rejectedAt });

        expect(document.body.textContent).not.toContain(
            'users.mfa.recovery_rejected',
        );
    });
});
