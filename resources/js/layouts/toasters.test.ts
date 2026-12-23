// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { toast } from 'svelte-sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: { props: {}, url: '/login' },
}));

import AuthLayout from './AuthLayout.svelte';
import FocusLayout from './FocusLayout.svelte';

// A toast needs a Toaster on the page, or nobody sees it: the rate limit (lib/throttled.ts) is told by one. The
// pages without the app frame (sign-in, second factor, invitation, first run) have the AuthLayout, the wizard the
// FocusLayout; neither may be without one.

let mounted: ReturnType<typeof mount> | null = null;

beforeEach(() => {
    // jsdom has no matchMedia; the toaster asks for the colour scheme.
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
    }));
});

afterEach(() => {
    if (mounted) {
        void unmount(mounted);
        mounted = null;
    }
    document.body.innerHTML = '';
});

async function shows(layout: Component<any>): Promise<boolean> {
    mounted = mount(layout, { target: document.body, props: { title: 'x' } });
    flushSync();
    toast.error('request.throttled.visible');
    await tick();
    await new Promise((resolve) => setTimeout(resolve, 50));

    return (
        document.body.textContent?.includes('request.throttled.visible') ??
        false
    );
}

describe('the layouts without the app frame', () => {
    it('show a toast: the sign-in pages (AuthLayout)', async () => {
        expect(await shows(AuthLayout as Component<any>)).toBe(true);
    });

    it('show a toast: the wizard (FocusLayout, the reference that always did)', async () => {
        expect(await shows(FocusLayout as Component<any>)).toBe(true);
    });
});
