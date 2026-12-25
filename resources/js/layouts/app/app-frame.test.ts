// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The app frame with its real navigation: the drawer of a phone, "About and licences" from the drawer and from the
// sidebar, and the title in the top bar.

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/dashboard' },
    navigate: [] as Array<() => void>,
    router: {
        reload: vi.fn(),
        get: vi.fn(),
        flushAll: vi.fn(),
        on: vi.fn((_: string, listener: () => void) => {
            inertia.navigate.push(listener);

            return () => {};
        }),
    },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/updates.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    startVersionChecks: () => () => {},
}));

const { default: Layout } = await import('./AppSidebarLayout.svelte');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    await tick();
    flushSync();
};

function render(title?: string): void {
    inertia.page.props = {
        translations: {},
        audience: 'operator',
        permissions: [],
        version: '1.0.0',
        auth: { user: { username: 'kim', display_name: null } },
    };
    app = mount(Layout as Component<Record<string, unknown>>, {
        target: document.body,
        props: title === undefined ? {} : { title },
    });
    flushSync();
}

const menu = () =>
    document.querySelector<HTMLButtonElement>('button[aria-label="nav.open"]')!;
const drawer = () => document.querySelector('#tr-nav-drawer');
const about = () =>
    [...document.querySelectorAll('[role="dialog"] h2')].find(
        (h) => h.textContent === 'about.title',
    );
const aboutButton = (scope: ParentNode) =>
    scope.querySelector<HTMLButtonElement>('.tr-nav-version')!;

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.navigate.length = 0;
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    // jsdom has no matchMedia; the toaster asks for it.
    window.matchMedia = () =>
        ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
            addListener: () => {},
            removeListener: () => {},
        }) as unknown as MediaQueryList;
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the app frame', () => {
    it('shows the product name in the top bar of a page without a title', () => {
        render();

        expect(document.querySelector('.tr-topbar-title')?.textContent).toBe(
            'Tesserarr',
        );
    });

    it('shows the title of the page', () => {
        render('nav.catalog');

        expect(document.querySelector('.tr-topbar-title')?.textContent).toBe(
            'nav.catalog',
        );
    });

    it('opens the navigation in a drawer and closes it when a link is followed', async () => {
        render();
        expect(drawer()).toBeNull();

        menu().click();
        await settle();
        expect(drawer()).not.toBeNull();
        expect(menu().getAttribute('aria-expanded')).toBe('true');

        inertia.navigate.forEach((listener) => listener());
        await settle();
        expect(drawer()).toBeNull();
    });

    it('closes the drawer before "About and licences" opens, and gives the focus back to the menu button', async () => {
        render();
        menu().click();
        await settle();

        aboutButton(drawer()!).click();
        await settle();
        expect(drawer()).toBeNull();
        expect(about()).toBeDefined();

        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();
        expect(about()).toBeUndefined();
        expect(document.activeElement).toBe(menu());
    });

    it('opens "About and licences" from the sidebar and gives the focus back to its button', async () => {
        render();
        const opener = aboutButton(document.querySelector('aside')!);
        opener.focus();

        opener.click();
        await settle();
        expect(about()).toBeDefined();

        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();
        expect(document.activeElement).toBe(opener);
    });
});
