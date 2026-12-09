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

const { default: HeaderButton } = await import('./HeaderButton.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown> = {}): Promise<void> {
    app = mount(HeaderButton as Component<Record<string, unknown>>, {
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

describe('Header button', () => {
    it('is a link to the entry on the sign-in page, with the divider only when asked for', async () => {
        await render();
        const link = document.querySelector('a')!;
        expect(link.getAttribute('href')).toBe('/auth/header');
        expect(link.textContent?.trim()).toBe('login.with_header');
        expect(document.querySelector('button')).toBeNull();
        expect(document.querySelector('.tr-divider')).toBeNull();

        void unmount(app!);
        document.body.innerHTML = '';
        await render({ divider: true });
        expect(document.querySelector('.tr-divider')).not.toBeNull();
    });

    it('hands the invitation token over in a POST and blocks the button meanwhile', async () => {
        await render({ token: 'abc' });
        expect(document.querySelector('a')).toBeNull();
        const button = document.querySelector('button')!;
        button.click();
        flushSync();

        expect(inertia.router.post.mock.calls[0][0]).toBe(
            '/auth/header/invitation',
        );
        expect(inertia.router.post.mock.calls[0][1]).toEqual({ token: 'abc' });
        expect(button.disabled).toBe(true);

        (
            inertia.router.post.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        expect(button.disabled).toBe(false);
    });

    it('shows an error', async () => {
        await render({ error: 'went wrong' });

        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'went wrong',
        );
    });
});
