// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { HeaderSettings } from '@/lib/header';
import type { PlexSettings } from '@/lib/plex';

// A page with several forms gets all its props again after each of them, also after a refused one. What a person
// has ticked or typed elsewhere on the page and not yet saved has to stay; a value that changed on the server is
// taken over.

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn(), get: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { reactive } =
    await import('@/components/users/second-factors.test-support.svelte');
const { default: PlexPanel } =
    await import('@/components/settings/PlexSettings.svelte');
const { default: HeaderPanel } =
    await import('@/components/settings/HeaderSettings.svelte');
const { default: SignIn } = await import('./settings/SignIn.svelte');
const { default: Roles } = await import('./Roles.svelte');
const { default: Audit } = await import('./Audit.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(
    component: unknown,
    props: Record<string, unknown>,
): Promise<void> {
    inertia.page.props = {
        translations: {},
        errors: {},
        permissions: ['settings.manage'],
    };
    app = mount(component as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

const one = <T extends Element>(selector: string): T =>
    document.querySelector<T & Element>(selector) as T;
const all = (selector: string) => [
    ...document.querySelectorAll<HTMLInputElement>(selector),
];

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

const plex: PlexSettings = {
    enabled: false,
    mfa_trust: 'require_own',
    options: ['require_own', 'trust'],
};

const header: HeaderSettings = {
    enabled: false,
    mfa_trust: 'require_own',
    options: ['require_own', 'trust'],
    configured: true,
    portal: 'Portal',
    subject_header: 'Remote-User-Id',
    name_header: 'Remote-Name',
    email_header: null,
    secret_header: 'X-Tesserarr-Header-Auth',
    proxies: ['192.0.2.7'],
    stable: true,
};

describe('A new answer while a choice is not yet saved', () => {
    it('keeps the Plex choice and takes over a stored change', async () => {
        const props = reactive({ plex: { ...plex } });
        await render(PlexPanel, props);
        all('input[type="radio"]')[1].click();
        flushSync();

        props.plex = { ...plex };
        flushSync();
        expect(all('input[type="radio"]')[1].checked).toBe(true);

        props.plex = { ...plex, enabled: true };
        flushSync();
        expect(one<HTMLInputElement>('input[type="checkbox"]').checked).toBe(
            true,
        );
        // Only the value that changed on the server is taken over, the other choice stays.
        expect(all('input[type="radio"]')[1].checked).toBe(true);
    });

    it('keeps the choices for the header sign-in', async () => {
        const props = reactive({ header: { ...header } });
        await render(HeaderPanel, props);
        one<HTMLInputElement>('input[type="checkbox"]').click();
        all('input[type="radio"]')[1].click();
        flushSync();

        props.header = { ...header };
        flushSync();

        expect(one<HTMLInputElement>('input[type="checkbox"]').checked).toBe(
            true,
        );
        expect(all('input[type="radio"]')[1].checked).toBe(true);
    });

    it('keeps the switch for everybody on the sign-in page', async () => {
        const accounts = {
            email_allowed: false,
            email_refusal: 'switched_off',
            invitation_days: 7,
        };
        const props = reactive({
            mfa: { everybody: false },
            accounts: { ...accounts },
        });
        await render(SignIn, props);
        const everybody = one<HTMLInputElement>(
            'input[aria-describedby="mfa-everybody-desc"]',
        );
        everybody.click();
        flushSync();

        props.mfa = { everybody: false };
        props.accounts = { ...accounts };
        flushSync();

        expect(everybody.checked).toBe(true);
        expect(
            one<HTMLButtonElement>('button[form="signin-general"]').disabled,
        ).toBe(false);
    });

    it('keeps the ticked boxes of a role, and takes over a role whose stored permissions changed', async () => {
        const roles = () => [
            {
                id: 3,
                name: 'helper',
                built_in: false,
                permissions: ['users.view'],
                members: 0,
            },
        ];
        const props = reactive({
            groups: [
                { key: 'users', permissions: ['users.view', 'audit.view'] },
            ],
            roles: roles(),
            grantable: ['users.view', 'audit.view'],
        });
        await render(Roles, props);
        const boxes = () => all('input[type="checkbox"]');
        boxes()[1].click();
        flushSync();

        // The same roles again, as after a refused new role.
        props.roles = roles();
        flushSync();
        expect(boxes().map((b) => b.checked)).toEqual([true, true]);

        props.roles = [{ ...roles()[0], permissions: ['audit.view'] }];
        flushSync();
        expect(boxes().map((b) => b.checked)).toEqual([false, true]);
    });

    it('keeps the text typed into the audit search', async () => {
        const filters = { period: '7d', source: 'all', who: null, q: null };
        const props = reactive({
            entries: [],
            total: 0,
            newer: null,
            older: null,
            filters: { ...filters } as Record<string, string | null>,
            people: [],
        });
        await render(Audit, props);
        const search = one<HTMLInputElement>('input[type="search"]');
        search.value = 'bob';
        search.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();

        props.filters = { ...filters };
        flushSync();
        expect(search.value).toBe('bob');

        props.filters = { ...filters, q: 'alice' };
        flushSync();
        expect(search.value).toBe('alice');
    });
});
