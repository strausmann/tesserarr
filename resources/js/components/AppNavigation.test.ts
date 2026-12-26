// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: AppNavigation } = await import('./AppNavigation.svelte');

let app: ReturnType<typeof mount> | undefined;

function render(
    shared: Record<string, unknown>,
    url = '/account',
    props: Record<string, unknown> = {},
): void {
    inertia.page.url = url;
    inertia.page.props = { translations: {}, ...shared };
    app = mount(AppNavigation as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
}

const text = (selector: string) =>
    document.querySelector(selector)?.textContent?.replace(/\s+/g, ' ').trim();

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the navigation', () => {
    it('names an account by its display name, and by the name of its role', () => {
        render({
            audience: 'operator',
            role: 'operator',
            permissions: [],
            version: '1.2.3',
            auth: { user: { username: 'kim', display_name: 'Kim Example' } },
        });

        expect(text('.tr-nav-account')).toBe(
            'Kim Example roles.name.operator · nav.account',
        );
    });

    it.each([
        ['Deputy', 'Deputy'],
        [null, 'users.no_role'],
    ])('calls an account with the role %s no operator', (role, label) => {
        render({
            audience: 'operator',
            role,
            auth: { user: { username: 'kim', display_name: null } },
        });

        expect(text('.tr-nav-account')).toBe(`kim ${label} · nav.account`);
    });

    it('falls back to the username, and marks the page a friend is on', () => {
        render(
            {
                audience: 'friend',
                auth: { user: { username: 'sam', display_name: null } },
            },
            '/account',
        );

        expect(text('.tr-nav-account')).toBe(
            'sam nav.role.friend · nav.account',
        );
        const current = document.querySelectorAll('nav [aria-current="page"]');
        expect([...current].map((link) => link.textContent?.trim())).toEqual([
            'nav.account',
        ]);
    });

    it('offers no account, no sign-out and no version to a guest', () => {
        render({}, '/');

        expect(document.querySelector('.tr-nav-foot')).toBeNull();
    });

    it('works without anyone listening for "About and licences"', () => {
        render({
            audience: 'operator',
            auth: { user: { username: 'kim', display_name: null } },
        });
        const about =
            document.querySelector<HTMLButtonElement>('.tr-nav-version')!;

        expect(() => about.click()).not.toThrow();
    });

    it('hands the pressed button to who opens "About and licences"', () => {
        const onabout = vi.fn();
        render(
            {
                audience: 'operator',
                auth: { user: { username: 'kim', display_name: null } },
            },
            '/',
            { onabout },
        );
        const about =
            document.querySelector<HTMLButtonElement>('.tr-nav-version')!;

        about.click();

        expect(onabout).toHaveBeenCalledWith(about);
    });
});
