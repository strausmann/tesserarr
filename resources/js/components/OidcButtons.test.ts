// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: { translations: {} } as Record<string, unknown>, url: '/' },
    router: { post: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: OidcButtons } = await import('./OidcButtons.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown>): Promise<void> {
    app = mount(OidcButtons as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.post.mockClear();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('OIDC buttons', () => {
    it('shows one button per provider in the given order, with its logo or a neutral symbol', async () => {
        await render({
            providers: [
                { slug: 'home', name: 'Home', logo: null },
                {
                    slug: 'firm',
                    name: 'Firm',
                    logo: '/auth/oidc/logos/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                },
            ],
        });
        const buttons = [...document.querySelectorAll('button')];
        expect(buttons.map((b) => b.textContent?.trim())).toEqual([
            'login.with_provider',
            'login.with_provider',
        ]);
        expect(buttons[0].querySelector('svg')).not.toBeNull();
        expect(buttons[1].querySelector('img')?.getAttribute('src')).toBe(
            '/auth/oidc/logos/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        );
        expect(buttons[1].querySelector('img')?.getAttribute('alt')).toBe('');
    });

    it('falls back to the shield when the logo does not load', async () => {
        await render({
            providers: [
                {
                    slug: 'firm',
                    name: 'Firm',
                    logo: '/auth/oidc/logos/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
                },
            ],
        });
        document.querySelector('img')!.dispatchEvent(new Event('error'));
        flushSync();
        expect(document.querySelector('img')).toBeNull();
        expect(document.querySelector('button svg')).not.toBeNull();
    });

    it('shows nothing without providers', async () => {
        await render({ providers: [], error: 'x' });
        expect(document.querySelector('button')).toBeNull();
        expect(document.body.textContent).not.toContain('x');
    });

    it('starts the sign-in of the provider and blocks the buttons meanwhile', async () => {
        await render({
            providers: [
                { slug: 'home', name: 'Home', logo: null },
                { slug: 'firm', name: 'Firm', logo: null },
            ],
        });
        document.querySelectorAll('button')[1].click();
        flushSync();

        expect(inertia.router.post.mock.calls[0][0]).toBe(
            '/auth/oidc/firm/start',
        );
        expect(inertia.router.post.mock.calls[0][1]).toEqual({
            intent: 'sign_in',
        });
        expect(
            [...document.querySelectorAll('button')].every((b) => b.disabled),
        ).toBe(true);

        (
            inertia.router.post.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        expect(
            [...document.querySelectorAll('button')].some((b) => b.disabled),
        ).toBe(false);
    });

    it('redeems the invitation token and shows an error', async () => {
        await render({
            providers: [{ slug: 'home', name: 'Home', logo: null }],
            token: 'abc',
            error: 'refused',
        });
        document.querySelector('button')!.click();

        expect(inertia.router.post.mock.calls[0][1]).toEqual({
            intent: 'redeem',
            token: 'abc',
        });
        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'refused',
        );
    });
});
