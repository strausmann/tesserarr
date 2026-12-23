// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { OidcProviderRow } from '@/lib/oidc-providers';

const inertia = vi.hoisted(() => ({
    page: {
        props: { translations: {}, errors: {} } as Record<string, unknown>,
        url: '/',
    },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: OidcProviders } = await import('./OidcProviders.svelte');

const home: OidcProviderRow = {
    id: 7,
    slug: 'home',
    display_name: 'Home',
    issuer: 'https://auth.example.org/application/o/tesserarr/',
    client_id: 'tesserarr',
    has_secret: true,
    scopes: 'openid email profile',
    enabled: true,
    mfa_trust: 'require_own',
    max_age: 300,
    sort_order: 0,
    auto_link_by_verified_email: false,
    logo: null,
    users: 4,
    callback_url: 'https://tesserarr.example.org/auth/oidc/home/callback',
};

let app: ReturnType<typeof mount> | undefined;

async function render(providers: OidcProviderRow[]): Promise<void> {
    app = mount(OidcProviders as Component<Record<string, unknown>>, {
        target: document.body,
        props: { providers },
    });
    flushSync();
    await tick();
}

function input(label: string): HTMLInputElement {
    const node = [...document.querySelectorAll('label')].find((l) =>
        l.textContent?.trim().startsWith(label),
    );
    const id = node?.getAttribute('for');

    return (
        id ? document.getElementById(id) : node?.querySelector('input')
    ) as HTMLInputElement;
}

function type(field: HTMLInputElement, value: string): void {
    field.value = value;
    field.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

function buttonNamed(name: string): HTMLButtonElement {
    return [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === name,
    ) as HTMLButtonElement;
}

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.put.mockClear();
    inertia.router.post.mockClear();
    inertia.router.delete.mockClear();
    inertia.page.props.errors = {};
    confirmation.ensureConfirmed.mockReset();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('OIDC providers of the sign-in settings', () => {
    it('adds a provider with a slug made from its name and the safe defaults', async () => {
        await render([]);
        expect(document.body.textContent).toContain('oidc.empty');
        expect(document.body.textContent).toContain('oidc.edit.new');

        type(input('oidc.field.display_name'), 'Heim Anmeldung');
        type(input('oidc.field.issuer'), 'https://auth.example.org/');
        type(input('oidc.field.client_id'), 'tesserarr');
        type(input('oidc.field.client_secret'), 'synthetic');
        buttonNamed('oidc.save').form!.requestSubmit();
        await tick();
        // A new provider needs a fresh second factor first.
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'oidc_provider',
            'confirmation.action.oidc_provider',
        );

        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/sign-in/oidc',
            expect.objectContaining({
                slug: 'heim-anmeldung',
                display_name: 'Heim Anmeldung',
                client_secret: 'synthetic',
                mfa_trust: 'require_own',
                auto_link_by_verified_email: false,
                max_age: 300,
            }),
            expect.anything(),
        );
    });

    it('edits a provider without sending its secret, and shows the redirect address', async () => {
        await render([home]);
        expect(document.body.textContent).toContain(
            'auth.example.org/…/tesserarr/',
        );
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();

        expect(document.body.textContent).toContain('oidc.edit.title');
        expect(document.body.textContent).toContain(home.callback_url);
        type(input('oidc.field.display_name'), 'Renamed');
        buttonNamed('oidc.save').form!.requestSubmit();
        await tick();
        // A new name is no security setting: no confirmation.
        expect(confirmation.ensureConfirmed).not.toHaveBeenCalled();

        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7',
            expect.objectContaining({
                display_name: 'Renamed',
                slug: 'home',
                client_secret: '',
            }),
            expect.anything(),
        );
    });

    it('saves the switch and the trust of a provider at once', async () => {
        await render([home]);
        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"]',
        )!;
        toggle.click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledOnce(),
        );
        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            enabled: false,
            mfa_trust: 'require_own',
            client_secret: '',
        });

        document
            .querySelector<HTMLInputElement>('input[value="trust_if_proven"]')!
            .click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledTimes(2),
        );
        expect(inertia.router.put.mock.calls[1][1]).toMatchObject({
            mfa_trust: 'trust_if_proven',
            enabled: true,
        });
    });

    it('warns when auto-link is switched on', async () => {
        await render([]);
        const warning = document.getElementById('oidc-autolink-warning')!;
        expect(warning.getAttribute('role')).toBeNull();
        input('oidc.field.auto_link').click();
        flushSync();
        expect(warning.getAttribute('role')).toBe('alert');
        expect(warning.textContent).toBe('oidc.field.auto_link_warning');
    });

    it('asks before removing a provider and then removes it', async () => {
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        expect(document.body.textContent).toContain('oidc.danger.body_users');
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();

        const confirm = [...document.querySelectorAll('button')]
            .filter((b) => b.textContent?.trim() === 'oidc.remove')
            .pop()!;
        confirm.click();
        // Removing needs a fresh second factor first (task review M6).
        await vi.waitFor(() =>
            expect(inertia.router.delete).toHaveBeenCalledWith(
                '/settings/sign-in/oidc/7',
                expect.anything(),
            ),
        );
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'oidc_provider',
            'confirmation.action.oidc_provider',
        );
        (
            inertia.router.delete.mock.calls[0][1] as { onSuccess: () => void }
        ).onSuccess();
        flushSync();
        await tick();
        expect(document.body.textContent).toContain('oidc.edit.new');
    });

    it('removes nothing when the second factor is not confirmed', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();
        [...document.querySelectorAll('button')]
            .filter((b) => b.textContent?.trim() === 'oidc.remove')
            .pop()!
            .click();
        await vi.waitFor(() =>
            expect(confirmation.ensureConfirmed).toHaveBeenCalledOnce(),
        );
        await tick();
        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('uploads a logo for a saved provider and removes it again', async () => {
        await render([{ ...home, logo: '/auth/oidc/logos/' + 'a'.repeat(64) }]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();

        const shown =
            document.querySelector<HTMLImageElement>('img.tr-oidc-logo')!;
        expect(shown.getAttribute('src')).toBe(
            '/auth/oidc/logos/' + 'a'.repeat(64),
        );
        const field =
            document.querySelector<HTMLInputElement>('input[type="file"]')!;
        expect(field.accept).toBe('image/png,image/jpeg,image/webp');

        const file = new File(
            [new Uint8Array([0x89, 0x50, 0x4e, 0x47])],
            'logo.png',
            { type: 'image/png' },
        );
        Object.defineProperty(field, 'files', { value: [file] });
        field.dispatchEvent(new Event('change', { bubbles: true }));
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7/logo',
            { logo: file },
            expect.objectContaining({ forceFormData: true }),
        );

        buttonNamed('oidc.logo.remove').click();
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7/logo',
            expect.anything(),
        );
    });

    it('asks to save a new provider before its logo', async () => {
        await render([]);
        expect(document.querySelector('input[type="file"]')).toBeNull();
        expect(document.body.textContent).toContain('oidc.logo.after_save');
    });

    it('shows the errors of the server under their fields', async () => {
        inertia.page.props.errors = { issuer: 'not https' };
        await render([]);
        expect(document.body.textContent).toContain('not https');
    });

    it('keeps the dialog open and shows the refusal when accounts would be left without a way in (ADR-0022)', async () => {
        inertia.page.props.errors = {
            provider:
                'Accounts that would be left without a way to sign in: 3.',
        };
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();

        expect(
            document.querySelector('#oidc-provider-error')?.textContent,
        ).toContain('left without a way to sign in: 3');
        expect(
            document
                .querySelector('#oidc-provider-error')
                ?.getAttribute('role'),
        ).toBe('alert');
    });

    it('shows the refusal of a switch-off under the list and sets the switch back', async () => {
        inertia.page.props.errors = {
            enabled: 'Accounts that would be left without a way to sign in: 1.',
        };
        await render([home]);
        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"]',
        )!;
        toggle.click();
        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(toggle.checked).toBe(false);

        (
            inertia.router.put.mock.calls[0][2] as { onError: () => void }
        ).onError();

        expect(toggle.checked).toBe(true);
        expect(
            document.querySelector('#oidc-enabled-error')?.textContent,
        ).toContain('without a way to sign in: 1');
        // The refusal describes the switch that was used, not the provider open in the form below.
        expect(toggle.getAttribute('aria-describedby')).toBe(
            'oidc-enabled-error',
        );
    });
});
