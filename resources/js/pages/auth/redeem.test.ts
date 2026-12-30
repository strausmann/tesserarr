// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { followDoor, resetDoor } from '@/lib/door.svelte';
import * as page from '@/lib/reload';

const inertia = vi.hoisted(() => ({
    page: { props: { errors: {} } as Record<string, unknown>, url: '/invite' },
    router: { post: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Redeem } = await import('./Redeem.svelte');

const TOKEN = 'a'.repeat(43);

const invitation = (more: Record<string, unknown> = {}) => ({
    kind: 'recovery',
    inviter: null,
    expires_at: '2027-01-01T00:00:00+00:00',
    account: 'sam',
    second_factor: true,
    unproven: ['oidc:idp', 'plex', 'header'],
    ...more,
});

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown> = {}): Promise<void> {
    window.history.replaceState(null, '', `/invite#${TOKEN}`);
    app = mount(Redeem as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            invitation: invitation(),
            methods: ['passkey', 'password'],
            oidc: [{ slug: 'idp', name: 'Portal', logo: null }],
            plex: true,
            header: true,
            ...props,
        },
    });
    flushSync();
    await tick();
}

const text = (): string => document.body.textContent ?? '';
const button = (name: string): HTMLButtonElement | undefined =>
    [...document.querySelectorAll('button')].find((b) =>
        b.textContent!.includes(name),
    );
const providers = (): HTMLButtonElement[] =>
    ['login.with_provider', 'login.with_plex', 'login.with_header'].map(
        (name) => button(name)!,
    );
const box = (): HTMLInputElement | null =>
    document.querySelector('input[type="checkbox"]');

beforeEach(() => {
    resetDoor();
    document.body.innerHTML = '';
    inertia.router.post.mockReset();
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', '/');
});

describe('recovery of an account that has a factor', () => {
    it('locks the providers that do not prove it until the box is ticked, and sends the tick', async () => {
        await render();

        expect(text()).toContain('invitations.redeem.second_factor_password');
        expect(providers().map((b) => b.disabled)).toEqual([true, true, true]);

        box()!.click();
        flushSync();
        expect(providers().map((b) => b.disabled)).toEqual([
            false,
            false,
            false,
        ]);
        for (const provider of providers()) {
            provider.click();
        }

        expect(inertia.router.post.mock.calls.map((call) => call[1])).toEqual(
            Array.from({ length: 3 }, () =>
                expect.objectContaining({
                    token: TOKEN,
                    second_factor_acknowledged: '1',
                }),
            ),
        );
    });

    it('names no passkey where passkeys are switched off', async () => {
        await render({ methods: ['password'] });

        expect(text()).toContain(
            'invitations.redeem.second_factor_password_only',
        );
    });

    it('asks no tick for a trusted provider', async () => {
        await render({ invitation: invitation({ unproven: ['plex'] }) });

        expect(providers().map((b) => b.disabled)).toEqual([
            false,
            true,
            false,
        ]);
    });

    it('says nothing without a factor', async () => {
        await render({
            invitation: invitation({ second_factor: false, unproven: [] }),
        });

        expect(box()).toBeNull();
        expect(text()).not.toContain('second_factor');
        expect(providers().map((b) => b.disabled)).toEqual([
            false,
            false,
            false,
        ]);
    });
});

describe('a session that still owes its factor', () => {
    it('offers the factor or signing out instead of ways that lead to the door', async () => {
        await render({ owes: 'challenge' });

        expect(button('invitations.redeem.start')).toBeUndefined();
        expect(button('login.with_plex')).toBeUndefined();
        expect(
            document.querySelector('a[href="/mfa/challenge"]'),
        ).not.toBeNull();
        expect(text()).toContain('invitations.redeem.signed_in');
    });

    it('signs out and opens the same link again, the token back in the fragment', async () => {
        const reload = vi
            .spyOn(page, 'reload')
            .mockImplementation(() => undefined);
        const fetch = vi.fn(async () => new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetch);
        await render({ owes: 'enroll' });
        expect(window.location.hash).toBe('');

        button('invitations.redeem.sign_out')!.click();
        await vi.waitFor(() => expect(reload).toHaveBeenCalledOnce());

        expect(fetch).toHaveBeenCalledWith(
            '/logout',
            expect.objectContaining({ method: 'POST' }),
        );
        expect(window.location.hash).toBe(`#${TOKEN}`);
    });

    it.each([
        ['a refusal', async () => new Response(null, { status: 419 })],
        ['no connection', async () => Promise.reject(new TypeError('offline'))],
    ])('stays and says so on %s', async (_name, send) => {
        const reload = vi
            .spyOn(page, 'reload')
            .mockImplementation(() => undefined);
        vi.stubGlobal('fetch', vi.fn(send));
        await render({ owes: 'challenge' });

        button('invitations.redeem.sign_out')!.click();
        await vi.waitFor(() =>
            expect(text()).toContain('invitations.redeem.sign_out_failed'),
        );

        expect(reload).not.toHaveBeenCalled();
        expect(button('invitations.redeem.sign_out')!.disabled).toBe(false);
        expect(window.location.hash).toBe('');
    });
});

describe('a sign-in elsewhere after the page was opened', () => {
    const refusal = (): Response =>
        new Response(
            JSON.stringify({
                error: 'mfa_required',
                next: 'challenge',
                background: false,
            }),
            { status: 403 },
        );

    it.each([
        ['on the first step', {}],
        [
            'on the step of the first factor',
            { reservation: { invitation: 1, until: '2027-01-01' } },
        ],
    ])('answers a refused press with the choice, %s', async (_name, props) => {
        await render(props);
        expect(text()).not.toContain('invitations.redeem.signed_in');

        await followDoor(refusal());
        flushSync();

        expect(text()).toContain('invitations.redeem.signed_in');
        expect(
            document.querySelector('a[href="/mfa/challenge"]'),
        ).not.toBeNull();
        expect(button('invitations.redeem.sign_out')).toBeDefined();
        expect(button('login.with_plex')).toBeUndefined();
    });
});
