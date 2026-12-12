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

const { default: PlexButton } = await import('./PlexButton.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown> = {}): Promise<void> {
    app = mount(PlexButton as Component<Record<string, unknown>>, {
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

describe('Plex button', () => {
    it('shows one button, with the divider only when asked for', async () => {
        await render();
        expect(document.querySelector('button')?.textContent?.trim()).toBe(
            'login.with_plex',
        );
        expect(document.querySelector('.tr-divider')).toBeNull();
    });

    it('draws the divider when no OIDC button above has drawn it', async () => {
        await render({ divider: true });
        expect(document.querySelector('.tr-divider')).not.toBeNull();
    });

    it('starts the sign-in and blocks the button meanwhile', async () => {
        await render();
        const button = document.querySelector('button')!;
        button.click();
        flushSync();

        expect(inertia.router.post.mock.calls[0][0]).toBe('/auth/plex/start');
        expect(inertia.router.post.mock.calls[0][1]).toEqual({
            intent: 'sign_in',
        });
        expect(button.disabled).toBe(true);

        (
            inertia.router.post.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        expect(button.disabled).toBe(false);
    });

    it('redeems the invitation token and shows an error', async () => {
        await render({ token: 'abc', error: 'went wrong' });
        document.querySelector('button')!.click();

        expect(inertia.router.post.mock.calls[0][1]).toEqual({
            intent: 'redeem',
            token: 'abc',
        });
        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'went wrong',
        );
    });
});
