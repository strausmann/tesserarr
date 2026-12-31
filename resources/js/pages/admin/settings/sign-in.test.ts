// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { put: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
const confirmation = vi.hoisted(() => ({ ensureConfirmed: vi.fn() }));
vi.mock('@/lib/confirmation.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    ensureConfirmed: confirmation.ensureConfirmed,
}));

const { default: SignIn } = await import('./SignIn.svelte');

let app: ReturnType<typeof mount> | undefined;

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.put.mockClear();
    confirmation.ensureConfirmed.mockReset();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Sign-in settings: second factor', () => {
    it('saves the switch for everybody once it changed; the rule for operators is fixed', async () => {
        inertia.page.props = { translations: {} };
        app = mount(SignIn as Component<Record<string, unknown>>, {
            target: document.body,
            props: { mfa: { everybody: false } },
        });
        flushSync();
        await tick();

        const [everybody, operators] = [
            ...document.querySelectorAll<HTMLInputElement>(
                'input[type="checkbox"]',
            ),
        ];
        const save = document.querySelector<HTMLButtonElement>(
            'button[form="signin-general"]',
        )!;
        expect(everybody.checked).toBe(false);
        expect(operators.checked && operators.disabled).toBe(true);
        expect(save.disabled).toBe(true);

        everybody.click();
        flushSync();
        expect(save.disabled).toBe(false);
        save.form!.requestSubmit();
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in',
            { mfa_everybody: true },
            expect.anything(),
        );
        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
    });
});

describe('Sign-in settings: accounts and invitations', () => {
    async function render(
        accounts: Record<string, unknown>,
        permissions: string[] = ['login_methods.manage', 'settings.manage'],
    ) {
        inertia.page.props = { translations: {}, permissions };
        app = mount(SignIn as Component<Record<string, unknown>>, {
            target: document.body,
            props: { mfa: { everybody: false }, accounts },
        });
        flushSync();
        await tick();
    }

    it('saves the address switch with the one Speichern button of the page, and passkey and password have no switch', async () => {
        await render({
            email_allowed: false,
            email_refusal: 'switched_off',
            invitation_days: 14,
        });

        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"][form="signin-general"]',
        )!;
        const save = document.querySelector<HTMLButtonElement>(
            'button[form="signin-general"]',
        )!;
        expect(save.disabled).toBe(true);
        // Passkey and password: shown as on, never changeable.
        const fixed = [
            ...document.querySelectorAll<HTMLInputElement>(
                '#method-passkey-desc, #method-password-desc',
            ),
        ].map(
            (element) =>
                (
                    element
                        .closest('label')!
                        .querySelector('input') as HTMLInputElement
                ).disabled,
        );
        expect(fixed).toEqual([true, true]);

        toggle.click();
        flushSync();
        expect(save.disabled).toBe(false);
        save.form!.requestSubmit();
        await tick();
        // The address switch needs a fresh second factor, like the mail settings.
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'mail_settings',
            'confirmation.action.email_allowed',
        );
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in',
            { email_allowed: true },
            expect.anything(),
        );
        expect(document.body.textContent).toContain(
            'signin_settings.invitation_days',
        );
    });

    it('says what keeps an address out although the switch is on, and nothing when all is well', async () => {
        await render({
            email_allowed: true,
            email_refusal: 'no_transport',
            invitation_days: 7,
        });
        expect(document.body.textContent).toContain(
            'signin_settings.email_blocker.no_transport',
        );
        document.body.innerHTML = '';

        await render({
            email_allowed: true,
            email_refusal: null,
            invitation_days: 7,
        });
        expect(document.body.textContent).not.toContain(
            'signin_settings.email_blocker',
        );
    });

    const off = {
        email_allowed: false,
        email_refusal: 'switched_off',
        invitation_days: 7,
    };
    const toggleSelector = 'input[role="switch"][form="signin-general"]';
    const submit = () =>
        document
            .querySelector<HTMLButtonElement>('button[form="signin-general"]')!
            .form!.requestSubmit();

    it('sends only what was changed, so a page left open turns nothing back', async () => {
        await render(off);
        document
            .querySelector<HTMLInputElement>('input[type="checkbox"]')!
            .click();
        flushSync();
        submit();
        await tick();

        expect(inertia.router.put.mock.calls[0][1]).toEqual({
            mfa_everybody: true,
        });
    });

    it('asks for a fresh confirmation before the second factor for everybody goes off', async () => {
        inertia.page.props = { translations: {} };
        confirmation.ensureConfirmed.mockResolvedValue(false);
        app = mount(SignIn as Component<Record<string, unknown>>, {
            target: document.body,
            props: { mfa: { everybody: true } },
        });
        flushSync();
        await tick();

        document
            .querySelector<HTMLInputElement>('input[type="checkbox"]')!
            .click();
        flushSync();
        document
            .querySelector<HTMLButtonElement>('button[form="signin-general"]')!
            .form!.requestSubmit();
        await tick();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'mfa_policy',
            'confirmation.action.mfa_policy',
        );
        expect(inertia.router.put).not.toHaveBeenCalled();
    });

    it('shows why the server refused the address switch', async () => {
        inertia.page.props = {
            translations: {},
            permissions: ['settings.manage'],
            errors: { confirmation: 'confirm-again' },
        };
        app = mount(SignIn as Component<Record<string, unknown>>, {
            target: document.body,
            props: { mfa: { everybody: false }, accounts: off },
        });
        flushSync();
        await tick();

        expect(
            document.querySelector('p.tr-error[role="alert"]')?.textContent,
        ).toBe('confirm-again');
    });

    it('sends nothing when the confirmation of the address switch is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render(off);
        document.querySelector<HTMLInputElement>(toggleSelector)!.click();
        flushSync();
        submit();
        await tick();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledOnce();
        expect(inertia.router.put).not.toHaveBeenCalled();
    });

    it('asks for no confirmation when only the second factor changes', async () => {
        await render(off);
        document
            .querySelector<HTMLInputElement>('input[type="checkbox"]')!
            .click();
        flushSync();
        submit();
        await tick();

        expect(confirmation.ensureConfirmed).not.toHaveBeenCalled();
        expect(inertia.router.put).toHaveBeenCalledOnce();
    });

    it('locks the address switch for an account without settings.manage and says why', async () => {
        await render(off, ['login_methods.manage']);

        expect(
            document.querySelector<HTMLInputElement>(toggleSelector)!.disabled,
        ).toBe(true);
        expect(document.body.textContent).toContain(
            'signin_settings.email_needs_right',
        );
    });
});
