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

// Which layouts the application has is read from app.ts, not listed here: a layout that is added there, with no
// toaster in it or in what it builds on, fails this test without anybody having to remember it. The text reading
// cannot tell a toaster that is switched off by a condition from one that is on; the two layouts that are mounted
// below show the behaviour (and why: a layout of the app frame needs a signed-in person's page props to mount).
const layoutSources = import.meta.glob<string>(
    '/resources/js/layouts/**/*.svelte',
    { query: '?raw', import: 'default', eager: true },
);
const appSource =
    Object.values(
        import.meta.glob<string>('/resources/js/app.ts', {
            query: '?raw',
            import: 'default',
            eager: true,
        }),
    )[0] ?? '';

/** The layouts the router hands out on their own (`return Name;`), by their path under /resources/js/layouts. */
function layoutsOfTheApp(): string[] {
    const imports = new Map<string, string>();
    for (const match of appSource.matchAll(
        /import (\w+) from '@\/layouts\/([^']+\.svelte)'/g,
    )) {
        imports.set(match[1], `/resources/js/layouts/${match[2]}`);
    }
    const returned = [...appSource.matchAll(/return (\w+);/g)]
        .map((match) => match[1])
        .filter((name) => imports.has(name));

    return [...new Set(returned.map((name) => imports.get(name) as string))];
}

/** A layout and the layouts it builds on, by their `@/layouts/` imports. */
function withWhatItBuildsOn(path: string, seen = new Set<string>()): string[] {
    if (seen.has(path)) {
        return [...seen];
    }
    seen.add(path);
    for (const match of (layoutSources[path] ?? '').matchAll(
        /from '@\/layouts\/([^']+\.svelte)'/g,
    )) {
        withWhatItBuildsOn(`/resources/js/layouts/${match[1]}`, seen);
    }

    return [...seen];
}

describe('every layout the app hands out', () => {
    it('is found in app.ts (the guard sees the layouts, or it guards nothing)', () => {
        expect(layoutsOfTheApp().sort()).toEqual([
            '/resources/js/layouts/AppLayout.svelte',
            '/resources/js/layouts/AuthLayout.svelte',
            '/resources/js/layouts/FocusLayout.svelte',
        ]);
    });

    it('has a toaster in it or in what it builds on', () => {
        const without = layoutsOfTheApp().filter(
            (path) =>
                !withWhatItBuildsOn(path).some((part) =>
                    /<Toaster\s*\/>/.test(layoutSources[part] ?? ''),
                ),
        );

        expect(without).toEqual([]);
    });
});

describe('the layouts without the app frame', () => {
    it('show a toast: the sign-in pages (AuthLayout)', async () => {
        expect(await shows(AuthLayout as Component<any>)).toBe(true);
    });

    it('show a toast: the wizard (FocusLayout, the reference that always did)', async () => {
        expect(await shows(FocusLayout as Component<any>)).toBe(true);
    });
});
