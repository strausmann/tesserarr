// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import de from '../../../../lang/de.json';
import en from '../../../../lang/en.json';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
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

const { default: RecoveryNotice } = await import('./RecoveryNotice.svelte');

let app: ReturnType<typeof mount> | undefined;

const entry = (way: string, id: number | null, name: string | null) => ({
    way,
    id,
    method: way === 'identity' ? 'plex' : null,
    name,
    created_at: way === 'password' ? null : '2026-01-02T10:00:00+00:00',
    last_used_at: way === 'passkey' ? '2026-01-03T10:00:00+00:00' : null,
});
const recovery = (more: Record<string, unknown> = {}) => ({
    switched_off: [
        entry('password', null, null),
        entry('passkey', 4, 'Old phone'),
        entry('identity', 9, null),
    ],
    waiting: null,
    app: true,
    passkeys: 1,
    email: 'alice@example.org',
    pgp: 'ABCD1234ABCD1234',
    ...more,
});

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    await tick();
    flushSync();
};

function render(value: unknown, translations: object = {}): void {
    inertia.page.props = { translations, errors: {} };
    app = mount(RecoveryNotice as Component<Record<string, unknown>>, {
        target: document.body,
        props: { recovery: value },
    });
    flushSync();
}

const named = (key: string) =>
    [...document.querySelectorAll('button')].filter(
        (b) => b.textContent?.trim() === key,
    );
const finish = (call: unknown[]) =>
    (call[call.length - 1] as { onFinish: () => void }).onFinish();

beforeEach(() => {
    document.body.innerHTML = '';
    vi.clearAllMocks();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the notice after a recovery', () => {
    it('leads to the sections of this page where each thing is changed', () => {
        render(recovery());
        const targets = [...document.querySelectorAll('a')].map((link) =>
            link.getAttribute('href'),
        );
        expect(targets).toEqual(['#h-passkeys', '#h-email', '#h-pgp']);
    });

    it('says what removing a linked sign-in gives up, only where one is switched off', () => {
        render(recovery());
        expect(document.body.textContent).toContain(
            'account.recovery.remove_hint',
        );
        void unmount(app!);
        document.body.innerHTML = '';
        render(recovery({ switched_off: [entry('password', null, null)] }));
        expect(document.body.textContent).not.toContain(
            'account.recovery.remove_hint',
        );
    });

    it('is not there without a recovery', () => {
        render(null);

        expect(document.querySelector('section')).toBeNull();
    });

    it('allows each way again after a fresh confirmation', async () => {
        render(recovery());

        const [password, passkey] = named('account.recovery.allow');
        password.click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'allow_sign_in',
            'confirmation.action.allow_sign_in',
        );
        expect(inertia.router.post).toHaveBeenLastCalledWith(
            '/account/switched-off/password',
            {},
            expect.anything(),
        );
        finish(inertia.router.post.mock.calls[0]);
        flushSync();

        passkey.click();
        await settle();
        expect(inertia.router.post).toHaveBeenLastCalledWith(
            '/account/switched-off/passkey/4',
            {},
            expect.anything(),
        );
    });

    it('removes a passkey like any passkey, and the others by their route', async () => {
        render(recovery());
        const [, passkey, identity] = named('account.recovery.remove');

        passkey.click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'remove_passkey',
            // No strings in this test: t() answers with the key.
            'confirmation.action.remove_passkey',
        );
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/user/passkeys/4',
            expect.anything(),
        );
        finish(inertia.router.delete.mock.calls[0]);
        flushSync();

        identity.click();
        await settle();
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/account/switched-off/identity/9',
            expect.anything(),
        );
    });

    it('sends nothing without the confirmation, and says when it fails', async () => {
        render(recovery());
        confirmation.ensureConfirmed.mockResolvedValueOnce(false);
        named('account.recovery.allow')[0].click();
        await settle();
        expect(inertia.router.post).not.toHaveBeenCalled();

        named('account.recovery.allow')[0].click();
        await settle();
        const options = inertia.router.post.mock.calls[0][2];
        options.onError({});
        options.onFinish();
        flushSync();
        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'account.recovery.failed',
        );
    });

    it.each(['confirmation', 'login_method'])(
        'says what the server says of a refused removal (%s), in sight',
        async (key) => {
            const scrolled = vi.fn();
            Element.prototype.scrollIntoView = scrolled;
            render(recovery());
            named('account.recovery.remove')[1].click();
            await settle();
            const options = inertia.router.delete.mock.calls[0][1];
            options.onError({ [key]: 'said by the server' });
            await options.onFinish();
            await settle();

            const alert = document.querySelector('[role="alert"]')!;
            expect(alert.textContent?.trim()).toBe('said by the server');
            expect(scrolled.mock.contexts).toContain(alert);
        },
    );

    it('takes an old refusal away once another action begins', async () => {
        render(recovery());
        named('account.recovery.allow')[0].click();
        await settle();
        const options = inertia.router.post.mock.calls[0][2];
        options.onError({ confirmation: 'confirm again' });
        await options.onFinish();
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();

        named('account.recovery.allow')[1].click();
        await settle();

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('cannot be closed while something is switched off or waits', () => {
        render(recovery({ waiting: { method: 'password', name: null } }));

        expect(named('account.recovery.reviewed')).toHaveLength(0);
        expect(document.body.textContent).toContain('account.recovery.waiting');
    });

    it('is closed once nothing is switched off', async () => {
        render(
            recovery({
                switched_off: [],
                app: false,
                email: null,
                pgp: null,
            }),
        );

        named('account.recovery.reviewed')[0].click();
        await settle();

        expect(inertia.router.post).toHaveBeenCalledWith(
            '/account/recovery-reviewed',
            {},
            expect.anything(),
        );
    });

    it.each([en, de])(
        'fills every placeholder of the shipped texts',
        (translations) => {
            render(
                recovery({ waiting: { method: 'oidc', name: 'Company' } }),
                translations,
            );

            const text = document.querySelector('section')!.textContent!;
            expect(text).not.toMatch(/[{}]|(?<=\s):[a-z]+\b/);
            expect(text).toContain('Company');
            expect(text).toContain('alice@example.org');
        },
    );

    it.each([
        ['en', en as Record<string, string>],
        ['de', de as Record<string, string>],
    ])(
        'names every action in the confirmation dialog in words (%s)',
        async (_, lines) => {
            render(recovery(), lines);
            const asked = async (button: string, nth: number) => {
                confirmation.ensureConfirmed.mockResolvedValueOnce(false);
                named(lines[button])[nth].click();
                await settle();
                const call = confirmation.ensureConfirmed.mock
                    .lastCall as unknown as string[];

                return call[1];
            };

            expect(await asked('account.recovery.allow', 0)).toBe(
                lines['confirmation.action.allow_sign_in'],
            );
            expect(await asked('account.recovery.remove', 1)).toBe(
                lines['confirmation.action.remove_passkey'].replace(
                    ':name',
                    'Old phone',
                ),
            );
            expect(await asked('account.recovery.remove', 2)).toBe(
                lines['confirmation.action.allow_sign_in'],
            );
        },
    );

    it('answers a waiting way with a rejection after a fresh confirmation, and says what to do if it was theirs', async () => {
        render(
            recovery({
                waiting: { method: 'password', name: null },
                factor: true,
            }),
        );

        expect(document.body.textContent).toContain(
            'account.recovery.accept_other_way',
        );
        named('account.recovery.reject')[0].click();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'answer_recovery',
            'confirmation.action.answer_recovery',
        );
        expect(inertia.router.post).toHaveBeenLastCalledWith(
            '/account/recovery/reject',
            {},
            expect.anything(),
        );
    });

    it('offers no answer without a second factor, and says why', () => {
        render(
            recovery({
                waiting: { method: 'password', name: null },
                factor: false,
            }),
        );

        expect(named('account.recovery.reject')).toHaveLength(0);
        expect(document.body.textContent).toContain(
            'account.recovery.no_factor',
        );
    });

    it.each([
        ['account.recovery.reviewed', { switched_off: [] }],
        [
            'account.recovery.reject',
            { waiting: { method: 'password', name: null }, factor: true },
        ],
    ])(
        'moves the focus to the heading of the page after %s',
        async (button, more) => {
            document.body.innerHTML =
                '<h1 class="tr-page-title" tabindex="-1">Account</h1>';
            render(recovery(more));

            named(button)[0].click();
            await settle();
            const options = inertia.router.post.mock.calls[0][2];
            options.onSuccess();

            expect(document.activeElement?.tagName).toBe('H1');
        },
    );

    it.each([
        ['account.recovery.allow', 0],
        ['account.recovery.remove', 1],
        ['account.recovery.remove', 2],
    ])(
        'keeps the pressed button usable while it asks, so that the focus can come back (%s %i)',
        async (name, nth) => {
            render(recovery());
            const button = named(name)[nth];
            const disabledWhileAsked: boolean[] = [];
            confirmation.ensureConfirmed.mockImplementationOnce(async () => {
                await tick();
                flushSync();
                disabledWhileAsked.push(button.disabled);
                // A second press while the question is open asks nothing.
                named('account.recovery.allow')[1].click();

                return false;
            });
            button.focus();
            button.click();
            await settle();

            expect(disabledWhileAsked).toEqual([false]);
            expect(document.activeElement).toBe(button);
            expect(confirmation.ensureConfirmed).toHaveBeenCalledTimes(1);
            expect(inertia.router.post).not.toHaveBeenCalled();
        },
    );

    it('brings the focus back to the pressed button when the action is refused', async () => {
        render(recovery());
        const button = named('account.recovery.allow')[0];
        button.focus();
        button.click();
        await settle();
        button.blur(); // what a browser does with a button that gets disabled
        const options = inertia.router.post.mock.calls[0][2];
        options.onError({});
        options.onFinish();
        await settle();

        expect(document.activeElement).toBe(button);
    });

    it('leaves the focus where the person went while a refused action ran', async () => {
        render(recovery());
        const button = named('account.recovery.allow')[0];
        button.focus();
        button.click();
        await settle();
        const link = document.querySelector('a')!;
        link.focus();
        const options = inertia.router.post.mock.calls[0][2];
        options.onError({});
        options.onFinish();
        await settle();

        expect(document.activeElement).toBe(link);
    });
});
