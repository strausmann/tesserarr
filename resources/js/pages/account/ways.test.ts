// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { delete: vi.fn(), post: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);

const { default: ConnectedWays } =
    await import('@/components/account/ConnectedWays.svelte');

type Opts = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const home = {
    id: 7,
    method: 'oidc',
    name: 'Home',
    linked_at: '2026-12-01T10:00:00+00:00',
};
let app: Record<string, unknown> | null = null;

async function render(
    ways: Record<string, unknown>,
    hasFactor = true,
    errors: Record<string, string> = {},
): Promise<void> {
    inertia.page.props = { translations: {}, errors };
    app = mount(ConnectedWays as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            ways: {
                password: false,
                passkeys: 1,
                identities: [home],
                only: false,
                targets: [],
                ...ways,
            },
            hasFactor,
        },
    });
    flushSync();
    await tick();
}

const button = (text: string) =>
    [...document.querySelectorAll<HTMLButtonElement>('button')].find(
        (b) =>
            b.textContent?.trim().startsWith(text) ||
            b.getAttribute('aria-label')?.startsWith(text),
    );
const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    flushSync();
    await tick();
};

beforeEach(() => {
    confirmation.ensureConfirmed.mockClear();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    inertia.router.post.mockReset();
    inertia.router.delete.mockReset();
});
afterEach(() => {
    if (app) void unmount(app);
    app = null;
    document.body.innerHTML = '';
});

describe('connected sign-in methods', () => {
    it('lists the ways the account has, one row each', async () => {
        await render({ password: true, passkeys: 2 });

        expect(document.body.textContent).toContain('account.ways.password');
        expect(document.body.textContent).toContain('account.ways.passkeys');
        expect(document.body.textContent).toContain('Home');
        expect(document.body.textContent).toContain('account.ways.none_left');
    });

    it('asks for a proof before it starts to connect, then posts the target', async () => {
        await render({
            targets: [
                { method: 'oidc', provider: 'firm', name: 'Firm' },
                { method: 'plex', provider: null, name: null },
            ],
        });

        button('account.ways.connect_with')!.click();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'link_identity',
            expect.any(String),
        );
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/account/identities/link',
            { method: 'oidc', provider: 'firm' },
            expect.any(Object),
        );
        const opts = inertia.router.post.mock.calls[0]![2] as Opts;
        opts.onError!({});
        flushSync();
        expect(document.body.textContent).toContain(
            'account.ways.connect_failed',
        );
        opts.onFinish!();
    });

    it.each([
        ['connect', 'link'],
        ['disconnect', 'login_method'],
    ])(
        'shows what the server says of a refused %s, not the general sentence',
        async (what, key) => {
            await render({
                targets: [{ method: 'plex', provider: null, name: null }],
            });
            if (what === 'connect') {
                button('account.ways.connect_with')!.click();
            } else {
                button('account.ways.edit')!.click();
                await settle();
                button('account.ways.disconnect')!.click();
            }
            await settle();
            const call =
                what === 'connect'
                    ? inertia.router.post.mock.calls[0]![2]
                    : inertia.router.delete.mock.calls[0]![1];
            (call as Opts).onError!({ [key]: 'said by the server' });
            flushSync();

            expect(document.body.textContent).toContain('said by the server');
            expect(document.body.textContent).not.toContain(`${what}_failed`);
        },
    );

    it('does not post when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render({
            targets: [{ method: 'plex', provider: null, name: null }],
        });

        button('account.ways.connect_with')!.click();
        await settle();

        expect(inertia.router.post).not.toHaveBeenCalled();
    });

    it('offers no connect button until a passkey or an authenticator app exists', async () => {
        await render(
            { targets: [{ method: 'plex', provider: null, name: null }] },
            false,
        );

        expect(button('account.ways.connect_with')!.disabled).toBe(true);
        expect(document.body.textContent).toContain('account.ways.need_factor');
    });

    it('disconnects an identity after a proof and closes the dialog', async () => {
        await render({});

        button('account.ways.edit')!.click();
        await settle();
        button('account.ways.disconnect')!.click();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'link_identity',
            expect.any(String),
        );
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/account/identities/7',
            expect.any(Object),
        );
        const opts = inertia.router.delete.mock.calls[0]![1] as Opts;
        opts.onError!({});
        flushSync();
        expect(document.body.textContent).toContain(
            'account.ways.disconnect_failed',
        );
        opts.onSuccess!();
        opts.onFinish!();
    });

    it('does not delete when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render({});

        button('account.ways.edit')!.click();
        await settle();
        button('account.ways.disconnect')!.click();
        await settle();

        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('says why the only way in cannot be disconnected', async () => {
        await render({ passkeys: 0, only: true });

        button('account.ways.edit')!.click();
        await settle();

        expect(document.body.textContent).toContain('account.ways.only');
        expect(button('account.ways.disconnect')!.disabled).toBe(true);
    });

    it('shows the answer of the server when it refuses', async () => {
        await render({}, true, { link: 'refused-link' });

        expect(document.body.textContent).toContain('refused-link');
    });

    it('leaves the refusal of another action to where that action was asked for', async () => {
        await render({}, true, { login_method: 'refused-elsewhere' });

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('says a refused disconnect once, in the dialog, and brings it into view', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        await render({});
        button('account.ways.edit')!.click();
        await settle();
        button('account.ways.disconnect')!.click();
        await settle();
        const opts = inertia.router.delete.mock.calls[0]![1] as Opts;
        opts.onError!({ login_method: 'said once' });
        await settle();

        const alerts = [...document.querySelectorAll('[role="alert"]')];
        expect(alerts.map((alert) => alert.textContent?.trim())).toEqual([
            'said once',
        ]);
        expect(alerts[0]!.closest('[role="dialog"]')).not.toBeNull();
        expect(scrolled.mock.contexts).toContain(alerts[0]);
    });

    it('takes the refusal of a connect away once a way is opened to disconnect', async () => {
        await render({
            targets: [{ method: 'plex', provider: null, name: null }],
        });
        button('account.ways.connect_with')!.click();
        await settle();
        const call = inertia.router.post.mock.calls[0]!;
        (call[2] as Opts).onError!({ link: 'not answering' });
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();

        button('account.ways.edit')!.click();
        await settle();

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('keeps its place on a refused connect and brings the message into view', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        await render({
            targets: [{ method: 'plex', provider: null, name: null }],
        });
        button('account.ways.connect_with')!.click();
        await settle();
        const call = inertia.router.post.mock.calls[0]!;
        expect(call[2]).toMatchObject({ preserveScroll: 'errors' });
        (call[2] as Opts).onError!({ confirmation: 'confirm again' });
        await settle();

        const alert = document.querySelector('[role="alert"]')!;
        expect(alert.textContent).toBe('confirm again');
        expect(scrolled.mock.contexts).toContain(alert);
    });

    it('lets a stale identity be disconnected even when it sits next to the only usable way', async () => {
        await render({
            passkeys: 0,
            only: true,
            identities: [
                { ...home, usable: true },
                {
                    id: 8,
                    method: 'oidc',
                    name: 'Old',
                    linked_at: null,
                    usable: false,
                },
            ],
        });
        const edits = [
            ...document.querySelectorAll<HTMLButtonElement>(
                'button[aria-haspopup="dialog"]',
            ),
        ];

        edits[0]!.click();
        await settle();
        expect(button('account.ways.disconnect')!.disabled).toBe(true);
    });

    it('enables the disconnect button of a stale identity', async () => {
        await render({
            passkeys: 0,
            only: true,
            identities: [
                { ...home, usable: true },
                {
                    id: 8,
                    method: 'oidc',
                    name: 'Old',
                    linked_at: null,
                    usable: false,
                },
            ],
        });
        const edits = [
            ...document.querySelectorAll<HTMLButtonElement>(
                'button[aria-haspopup="dialog"]',
            ),
        ];

        edits[1]!.click();
        await settle();
        expect(button('account.ways.disconnect')!.disabled).toBe(false);
        expect(document.body.textContent).not.toContain('account.ways.only');
    });
});
