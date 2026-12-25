// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createRawSnippet, flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: {
        props: {
            translations: {
                'search.open': 'Open search',
                'search.short': 'Type at least :n characters.',
                'search.count.one': 'One result',
                'search.count.other': ':count results',
                'search.empty': 'Nothing matches “:query”.',
                'dialog.close': 'Close',
            },
            errors: {},
        } as Record<string, unknown>,
        url: '/catalog',
    },
    router: { reload: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}) },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/components/AppNavigation.svelte', () => ({ default: () => {} }));
vi.mock('@/lib/updates.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    startVersionChecks: () => () => {},
}));

const { default: Layout } = await import('./AppSidebarLayout.svelte');
const { default: Harness } =
    await import('@/components/test/SearchHarness.svelte');
const { clearSearch, reportSearch, searchBar } =
    await import('@/lib/search-bar.svelte');
type Source = import('@/lib/search-bar.svelte').SearchSource;

let layout: ReturnType<typeof mount> | undefined;
let pages: Array<ReturnType<typeof mount>> = [];

const source = (over: Partial<Source> = {}): Source => ({
    label: 'Search the titles',
    hint: 'Type a title.',
    minLength: 3,
    lookup: async (query) => [
        { key: query, name: `Hit ${query}`, tag: 'Plex', sub: 'a line' },
    ],
    onpick: vi.fn(),
    ...over,
});

/** The media queries that have been asked for, so a test can turn the tablet. */
const media = new Map<
    string,
    { matches: boolean; listeners: Set<() => void> }
>();

function turn(query: string, matches: boolean): void {
    const state = media.get(query)!;
    state.matches = matches;
    for (const listener of state.listeners) listener();
    flushSync();
}

function frame(): void {
    media.clear();
    vi.stubGlobal('matchMedia', (query: string) => {
        const state = media.get(query) ?? {
            matches: false,
            listeners: new Set<() => void>(),
        };
        media.set(query, state);

        return {
            get matches() {
                return state.matches;
            },
            addEventListener: (_: string, listener: () => void) =>
                state.listeners.add(listener),
            removeEventListener: (_: string, listener: () => void) =>
                state.listeners.delete(listener),
            addListener: () => {},
            removeListener: () => {},
        };
    });
    window.matchMedia = globalThis.matchMedia;
    layout = mount(Layout as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            title: 'nav.catalog',
            children: createRawSnippet(() => ({
                render: () => '<div id="page"></div>',
            })),
        },
    });
    flushSync();
}

function page(s: Source) {
    const mounted = mount(Harness as Component<Record<string, unknown>>, {
        target: document.getElementById('page') as HTMLElement,
        props: { source: s },
    });
    pages.push(mounted);
    flushSync();

    return mounted;
}

const lupe = () =>
    document.querySelector<HTMLButtonElement>(
        'header button[aria-label="Open search"]',
    );

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    for (const mounted of pages) void unmount(mounted);
    pages = [];
    if (layout) void unmount(layout);
    layout = undefined;
    document.body.innerHTML = '';
    vi.useRealTimers();
    vi.clearAllMocks();
});

describe('the magnifier in the top bar of a phone', () => {
    it('is not there on a page without a search', () => {
        frame();

        expect(lupe()).toBeNull();
    });

    it('comes with the page that reports a search and goes with it', async () => {
        frame();
        const mounted = page(source());
        expect(lupe()).not.toBeNull();

        void unmount(mounted);
        pages = [];
        flushSync();
        await tick();

        expect(lupe()).toBeNull();
        expect(searchBar.source).toBeNull();
    });

    it('keeps the search of the page opened when the page left clears after it', () => {
        const left = Symbol('left');
        const opened = Symbol('opened');
        const mine = source({ label: 'opened' });
        reportSearch(left, source({ label: 'left' }));
        reportSearch(opened, mine);

        clearSearch(left);

        expect(searchBar.source?.label).toBe('opened');
        clearSearch(opened);
        expect(searchBar.source).toBeNull();
    });

    it('sits before the live sign, on the right of the bar, beside logo and title in the middle', () => {
        frame();
        page(source());
        const bar = document.querySelector('header.tr-topbar')!;

        expect([...bar.children].map((c) => c.className.split(' ')[0])).toEqual(
            ['tr-icon-button', 'tr-topbar-centre', 'tr-topbar-end'],
        );
        expect(
            bar.querySelector('.tr-topbar-centre .tr-topbar-title'),
        ).not.toBeNull();
        expect(
            bar.querySelector(
                '.tr-topbar-end button[aria-label="Open search"]',
            ),
        ).not.toBeNull();
    });

    it('opens the dialog, asks only from the minimum length, and shows two lines per hit', async () => {
        frame();
        const lookup = vi.fn(async (query: string) => [
            { key: query, name: `Hit ${query}`, tag: 'Plex', sub: 'a line' },
        ]);
        page(source({ lookup }));
        lupe()!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);

        const input =
            document.querySelector<HTMLInputElement>('input[type=search]')!;
        input.value = 'li';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(400);
        flushSync();
        expect(lookup).not.toHaveBeenCalled();
        expect(
            document.querySelector('.tr-search-hint')?.textContent,
        ).toContain('Type at least 3 characters.');

        input.value = 'lic';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(250);
        flushSync();
        expect(lookup).toHaveBeenCalledTimes(1);
        const hit = document.querySelector('.tr-search-hit')!;
        expect(hit.querySelector('.tr-search-hit-name')?.textContent).toContain(
            'Hit lic',
        );
        expect(hit.querySelector('.tr-tag')?.textContent).toBe('Plex');
        expect(hit.textContent).toContain('a line');
    });

    it('closes the dialog when the screen gets wide enough to hide the top bar', async () => {
        frame();
        page(source());
        lupe()!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);
        expect(document.querySelector('[role="dialog"]')).not.toBeNull();
        expect(document.documentElement.style.overflow).toBe('hidden');

        turn('(min-width: 1024px)', true);
        await vi.advanceTimersByTimeAsync(0);

        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(document.documentElement.style.overflow).toBe('');
        expect(document.activeElement?.id).toBe('main');
    });

    it('stays open when the screen changes but stays narrow', async () => {
        frame();
        page(source());
        lupe()!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);

        turn('(min-width: 1024px)', false);

        expect(document.querySelector('[role="dialog"]')).not.toBeNull();
    });

    it('gives a new page a new dialog: the query of the old page is gone', async () => {
        frame();
        page(source({ label: 'first' }));
        lupe()!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);
        const input =
            document.querySelector<HTMLInputElement>('input[type=search]')!;
        input.value = 'abc';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();

        reportSearch(Symbol('next'), source({ label: 'second' }));
        flushSync();
        await tick();

        expect(document.querySelector('input[type=search]')).toBeNull();
        lupe()!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);
        expect(
            document.querySelector<HTMLInputElement>('input[type=search]')!
                .value,
        ).toBe('');
    });
});
