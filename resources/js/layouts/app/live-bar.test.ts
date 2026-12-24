// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createRawSnippet, flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: {
        props: { translations: {}, errors: {} } as Record<string, unknown>,
        url: '/dashboard',
    },
    router: { reload: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}) },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
// The navigation needs the generated route modules, which the frame of this test does not: a component that draws nothing.
vi.mock('@/components/AppNavigation.svelte', () => ({ default: () => {} }));
vi.mock('@/lib/updates.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    startVersionChecks: () => () => {},
}));

const { default: Layout } = await import('./AppSidebarLayout.svelte');
const { default: LiveIndicator } =
    await import('@/components/LiveIndicator.svelte');
const { clearLive, liveBar, reportLive } =
    await import('@/lib/live-bar.svelte');

let layout: ReturnType<typeof mount> | undefined;
let indicator: ReturnType<typeof mount> | undefined;

function frame(): void {
    // The Toaster of the frame asks for the colour scheme of the window.
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => {},
        removeEventListener: () => {},
        addListener: () => {},
        removeListener: () => {},
    }));
    window.matchMedia = globalThis.matchMedia;
    layout = mount(Layout as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            title: 'dashboard.title',
            children: createRawSnippet(() => ({
                render: () => '<div id="page"></div>',
            })),
        },
    });
    flushSync();
}

function page(status: string): void {
    indicator = mount(LiveIndicator as Component<Record<string, unknown>>, {
        target: document.getElementById('page') as HTMLElement,
        props: { status },
    });
    flushSync();
}

const bar = () => document.querySelector('header [data-live-bar]');

afterEach(() => {
    if (indicator) void unmount(indicator);
    if (layout) void unmount(layout);
    indicator = layout = undefined;
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

describe('the live sign in the top bar of a phone', () => {
    it('shows nothing on a page without a live channel', () => {
        frame();

        expect(bar()).toBeNull();
    });

    it('shows the state of the page that reports one, and follows it', async () => {
        frame();
        page('connected');
        expect(bar()?.getAttribute('data-live-bar')).toBe('live');

        void unmount(indicator as never);
        indicator = undefined;
        page('disconnected');
        await tick();
        expect(bar()?.getAttribute('data-live-bar')).toBe('polling');
        // Short in the bar: the sentence of the page stays in the content.
        expect(bar()?.textContent).toContain('live.short_polling');
        expect(bar()?.textContent).not.toContain('live.polling');
    });

    it('leaves no old state behind when the page goes', async () => {
        frame();
        page('connected');
        expect(bar()).not.toBeNull();

        void unmount(indicator as never);
        indicator = undefined;
        flushSync();
        await tick();

        expect(bar()).toBeNull();
        expect(liveBar.status).toBeNull();
    });

    it('keeps the state of the page opened when the page left clears after it', () => {
        const left = Symbol('left');
        const opened = Symbol('opened');
        reportLive(left, 'connected');
        reportLive(opened, 'disconnected');

        clearLive(left);

        expect(liveBar.status).toBe('disconnected');
        clearLive(opened);
        expect(liveBar.status).toBeNull();
    });

    it('is the one announcement on a phone: the indicator in the content is for the wide layout', () => {
        frame();
        page('connected');

        expect(document.querySelector('[data-live]')?.className).toContain(
            'tr-only-wide',
        );
        expect(bar()?.className).toContain('tr-only-narrow');
        expect(bar()?.getAttribute('aria-live')).toBe('polite');
    });
});
