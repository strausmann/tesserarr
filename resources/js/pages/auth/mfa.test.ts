// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    router: { post: vi.fn(), visit: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
    currentConfirmation: vi.fn(() => null),
    settleConfirmation: vi.fn(),
}));
const passkeys = vi.hoisted(() => ({
    register: vi.fn(async () => ({})),
    verify: vi.fn(async () => ({})),
}));
const mfa = vi.hoisted(() => ({
    challengeWithPasskey: vi.fn(async () => '/users'),
    startTotp: vi.fn(async () => ({ ok: true })),
    totpSetup: vi.fn(async () => ({ qr: '<svg/>', key: 'ABCDEFGH' })),
    confirmTotp: vi.fn(async () => ({ ok: true })),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    // Reactive: a later answer of the server (new props) reaches the component as it does in the app.
    page: (await import('@/pages/admin/settings/mail-page.test-support.svelte'))
        .page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    Passkeys: passkeys,
}));
vi.mock('@/lib/mfa', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    ...mfa,
}));

const { page } =
    await import('@/pages/admin/settings/mail-page.test-support.svelte');
const { reactive } =
    await import('@/components/users/second-factors.test-support.svelte');
const { watchRefusals } = await import('@/lib/refusals');
const { default: MfaChallenge } = await import('./MfaChallenge.svelte');
const { default: MfaEnroll } = await import('./MfaEnroll.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(
    component: unknown,
    props: Record<string, unknown>,
): Promise<void> {
    page.props = {
        translations: {},
        errors: {},
        passkeys: { rp_id: 'tesserarr.example.org' },
    };
    app = mount(component as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    flushSync();
    await tick();
};

function button(text: string): HTMLButtonElement {
    const found = [
        ...document.querySelectorAll<HTMLButtonElement>('button'),
    ].find((b) => b.textContent?.trim() === text);
    if (!found) {
        throw new Error(`no button ${text}`);
    }

    return found;
}

function type(selector: string, value: string): HTMLInputElement {
    const input = document.querySelector<HTMLInputElement>(selector)!;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();

    return input;
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    for (const fn of [
        ...Object.values(inertia.router),
        ...Object.values(mfa),
        confirmation.ensureConfirmed,
        passkeys.register,
    ]) {
        fn.mockClear();
    }
    confirmation.ensureConfirmed.mockImplementation(async () => true);
    passkeys.register.mockImplementation(async () => ({}));
    mfa.challengeWithPasskey.mockImplementation(async () => '/users');
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('The challenge of the sign-in', () => {
    it('asks for the code of the app first and posts it to the challenge of the sign-in', async () => {
        await render(MfaChallenge, {
            mode: 'sign_in',
            ways: ['totp', 'recovery'],
        });
        expect(button('mfa.challenge.continue').disabled).toBe(true);
        const input = type('input[autocomplete="one-time-code"]', '123 456');
        expect(button('mfa.challenge.continue').disabled).toBe(false);
        input.form!.requestSubmit();
        await settle();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/two-factor-challenge',
            { code: '123456' },
            expect.anything(),
        );
        // No passkey and no sign-out while the account is not signed in.
        expect(document.body.textContent).not.toContain(
            'mfa.challenge.use_passkey',
        );
        expect(document.body.textContent).not.toContain('mfa.sign_out');
    });

    it('takes a recovery code instead', async () => {
        await render(MfaChallenge, {
            mode: 'sign_in',
            ways: ['totp', 'recovery'],
        });
        button('mfa.challenge.use_recovery').click();
        flushSync();
        const input = type('input[name], form input', ' abcde-fghjk ');
        input.form!.requestSubmit();
        await settle();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/two-factor-challenge',
            { recovery_code: 'abcde-fghjk' },
            expect.anything(),
        );
        button('mfa.challenge.use_code').click();
        flushSync();
        expect(
            document.querySelector('input[autocomplete="one-time-code"]'),
        ).not.toBeNull();
    });
});

describe('The challenge of a signed-in session', () => {
    it('offers the passkey first and goes where the server says', async () => {
        await render(MfaChallenge, {
            mode: 'session',
            ways: ['passkey', 'totp', 'recovery'],
        });
        button('mfa.challenge.with_passkey').click();
        await settle();
        expect(mfa.challengeWithPasskey).toHaveBeenCalledOnce();
        expect(inertia.router.visit).toHaveBeenCalledWith('/users');
    });

    it('explains a passkey that the browser refused', async () => {
        mfa.challengeWithPasskey.mockImplementation(async () => {
            throw new DOMException('cancelled', 'NotAllowedError');
        });
        await render(MfaChallenge, { mode: 'session', ways: ['passkey'] });
        button('mfa.challenge.with_passkey').click();
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();
        expect(inertia.router.visit).not.toHaveBeenCalled();
    });

    it('posts codes to the challenge of the session and offers to sign out', async () => {
        await render(MfaChallenge, {
            mode: 'session',
            ways: ['passkey', 'totp', 'recovery'],
        });
        button('mfa.challenge.use_code').click();
        flushSync();
        type(
            'input[autocomplete="one-time-code"]',
            '654321',
        ).form!.requestSubmit();
        await settle();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/mfa/challenge/totp',
            { code: '654321' },
            expect.anything(),
        );

        button('mfa.challenge.use_recovery').click();
        flushSync();
        type('form input', 'ABCDE-FGHJK').form!.requestSubmit();
        await settle();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/mfa/challenge/recovery',
            { recovery_code: 'ABCDE-FGHJK' },
            expect.anything(),
        );

        button('mfa.challenge.use_passkey').click();
        button('mfa.sign_out').click();
        expect(inertia.router.post).toHaveBeenCalledWith('/logout');
    });

    it('starts with a recovery code when that is the only way', async () => {
        await render(MfaChallenge, { mode: 'session', ways: ['recovery'] });
        expect(document.body.textContent).toContain(
            'mfa.challenge.recovery_hint',
        );
    });
});

describe('The challenge after a refused code', () => {
    /** The answer to a refused code: the same page again, with new props and the refusal. */
    async function answer(
        props: { ways: string[] },
        errors: Record<string, string>,
    ): Promise<void> {
        page.props = { ...page.props, errors };
        props.ways = [...props.ways];
        await settle();
    }

    it('stays on the recovery code and says why it was refused', async () => {
        const props = reactive({ mode: 'sign_in', ways: ['totp', 'recovery'] });
        await render(MfaChallenge, props);
        button('mfa.challenge.use_recovery').click();
        flushSync();
        type('form input', 'abcde-fghjk').form!.requestSubmit();
        await answer(props, { recovery_code: 'That code is wrong.' });

        expect(document.body.textContent).toContain(
            'mfa.challenge.recovery_hint',
        );
        expect(document.body.textContent).toContain('That code is wrong.');
    });

    it('stays on the code of the app of an account with a passkey', async () => {
        const props = reactive({
            mode: 'session',
            ways: ['passkey', 'totp', 'recovery'],
        });
        await render(MfaChallenge, props);
        button('mfa.challenge.use_code').click();
        flushSync();
        type(
            'input[autocomplete="one-time-code"]',
            '000000',
        ).form!.requestSubmit();
        await answer(props, { code: 'That code is wrong.' });

        expect(
            document.querySelector('input[autocomplete="one-time-code"]'),
        ).not.toBeNull();
        expect(document.body.textContent).toContain('That code is wrong.');
    });

    it.each([
        ['a click', false],
        ['Enter', true],
    ])(
        'moves the focus to the refused field after %s, where its message is read',
        async (_, inField) => {
            // lib/refusals.ts moves the focus: it is told of the visit as the router tells it.
            const told: Record<string, (event: CustomEvent) => void> = {};
            const stop = watchRefusals({
                on: (type: string, handler: (event: CustomEvent) => void) => {
                    told[type] = handler;

                    return () => delete told[type];
                },
            } as never);
            const props = reactive({ mode: 'sign_in', ways: ['totp'] });
            await render(MfaChallenge, props);
            const field = type('input[autocomplete="one-time-code"]', '000000');
            if (inField) {
                field.focus();
            }
            const arrivals = vi.fn();
            field.addEventListener('focus', arrivals);
            field.form!.requestSubmit();
            told.start!(
                new CustomEvent('start', { detail: { visit: { id: 'v' } } }),
            );
            page.props = { ...page.props, errors: { code: 'Wrong.' } };
            told.error!(
                new CustomEvent('error', {
                    detail: { errors: { code: 'Wrong.' }, visitId: 'v' },
                }),
            );
            await settle();
            await settle();
            stop();

            expect(document.activeElement).toBe(field);
            expect(arrivals).toHaveBeenCalledOnce();
            expect(field.getAttribute('aria-invalid')).toBe('true');
            expect(
                document.getElementById(
                    field.getAttribute('aria-describedby')!,
                )!.textContent,
            ).toBe('Wrong.');
            expect(document.querySelector('[role="alert"]')).toBeNull();
        },
    );

    it('goes back to the default way when the chosen one is gone', async () => {
        const props = reactive({
            mode: 'session',
            ways: ['passkey', 'totp', 'recovery'],
        });
        await render(MfaChallenge, props);
        button('mfa.challenge.use_recovery').click();
        flushSync();
        props.ways = ['passkey', 'totp'];
        await settle();

        expect(button('mfa.challenge.with_passkey')).toBeDefined();
    });
});

describe('The enrolment', () => {
    it('explains why and adds a passkey after the confirmation, then shows the codes', async () => {
        await render(MfaEnroll, {
            reason: 'administrative',
            has_password: true,
        });
        expect(document.body.textContent).toContain(
            'mfa.enroll.administrative',
        );
        button('account.passkeys.add').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'add_passkey',
            expect.any(String),
        );
        expect(passkeys.register).toHaveBeenCalledOnce();
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/account/recovery-codes',
        );
    });

    it('sets the app up after the confirmation', async () => {
        await render(MfaEnroll, { reason: 'everybody', has_password: true });
        expect(document.body.textContent).toContain('mfa.enroll.everybody');
        button('account.totp.setup').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'setup_totp',
            expect.any(String),
        );
        expect(mfa.startTotp).toHaveBeenCalledWith(false);
        type(
            '[role="dialog"] input[autocomplete="one-time-code"]',
            '123456',
        ).form!.requestSubmit();
        await settle();
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/account/recovery-codes',
        );
    });

    it('does nothing when the confirmation is cancelled, and explains a refused passkey', async () => {
        confirmation.ensureConfirmed.mockImplementation(async () => false);
        await render(MfaEnroll, {
            reason: 'administrative',
            has_password: true,
        });
        button('account.passkeys.add').click();
        button('account.totp.setup').click();
        await settle();
        expect(passkeys.register).not.toHaveBeenCalled();
        expect(mfa.startTotp).not.toHaveBeenCalled();

        confirmation.ensureConfirmed.mockImplementation(async () => true);
        passkeys.register.mockImplementation(async () => {
            throw new DOMException('cancelled', 'NotAllowedError');
        });
        button('account.passkeys.add').click();
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();
    });

    it('cannot confirm without a password and says whom to ask', async () => {
        await render(MfaEnroll, {
            reason: 'administrative',
            has_password: false,
            can_confirm: false,
        });
        expect(document.body.textContent).toContain('mfa.enroll.no_password');
        expect(button('account.passkeys.add').disabled).toBe(true);
        button('mfa.sign_out').click();
        expect(inertia.router.post).toHaveBeenCalledWith('/logout');
    });

    it('tells an account that came in through the proxy to ask for a recovery invitation (task 15)', async () => {
        await render(MfaEnroll, {
            reason: 'administrative',
            has_password: false,
            can_confirm: false,
            signed_in_via: 'header',
        });
        expect(document.body.textContent).toContain(
            'mfa.enroll.no_bootstrap_header',
        );
        expect(document.body.textContent).not.toContain(
            'mfa.enroll.no_password',
        );
        expect(button('account.passkeys.add').disabled).toBe(true);
    });

    it('lets an account without a password set up its factor after a fresh oidc sign-in (task 13)', async () => {
        await render(MfaEnroll, {
            reason: 'everybody',
            has_password: false,
            can_confirm: true,
        });
        expect(document.body.textContent).toContain('mfa.enroll.upstream');
        expect(document.body.textContent).not.toContain(
            'mfa.enroll.no_password',
        );
        expect(button('account.passkeys.add').disabled).toBe(false);
        expect(button('account.totp.setup').disabled).toBe(false);
    });

    it('names the missing factor when an account with a password cannot confirm', async () => {
        await render(MfaEnroll, {
            reason: 'everybody',
            has_password: true,
            can_confirm: false,
        });
        expect(document.body.textContent).toContain('confirmation.none');
        expect(button('account.totp.setup').disabled).toBe(true);
    });
});
