// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ensureConfirmed } from '@/lib/confirmation.svelte';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: {
        put: vi.fn(),
        post: vi.fn(),
        delete: vi.fn(),
        get: vi.fn(),
        patch: vi.fn(),
        reload: vi.fn(),
    },
}));

vi.mock('@/lib/mfa', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    resetFactor: vi.fn(async () => ({
        ok: true,
        url: 'https://example.org/invite#token',
        mail: 'none',
    })),
}));

// A fresh confirmation is given at once here; the dialog has its own tests.
vi.mock('@/lib/confirmation.svelte', async (original) => ({
    ...(await original()),
    ensureConfirmed: vi.fn(() => Promise.resolve(true)),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Index } = await import('./Index.svelte');
const { default: Activity } = await import('./Activity.svelte');
const { default: UserDetail } = await import('../admin/UserDetail.svelte');
const { default: RemoveAccount } =
    await import('../../components/users/RemoveAccount.svelte');
const { default: ConfirmEmail } = await import('../auth/ConfirmEmail.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(
    component: unknown,
    props: Record<string, unknown>,
    shared: Record<string, unknown> = {},
) {
    // No translations: every label shows its key, which the tests look for.
    inertia.page.props = { translations: {}, errors: {}, ...shared };
    app = mount(component as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    for (const fn of Object.values(inertia.router)) {
        fn.mockReset();
    }
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

const allowed = { allowed: true, reason: null };
const noEmail = {
    confirmed: null,
    pending: null,
    pending_until: null,
    entry: allowed,
};
const entry = (id: number, action = 'email.request') => ({
    id,
    at: '2026-11-27T10:00:00+00:00',
    who: 'alice',
    source: 'ui',
    action,
    subject: 'bob',
    outcome: id === 2 ? 'denied' : 'done',
});
const indexProps = (over: Record<string, unknown> = {}) => ({
    account: { username: 'alice', display_name: '' },
    email: noEmail,
    identities: [],
    suggestion: null,
    security: { passkeys: 0, two_factor: false },
    ways: {
        password: true,
        passkeys: 0,
        identities: [],
        only: true,
        targets: [],
    },
    activity: [],
    ...over,
});

const field = () =>
    document.querySelector<HTMLInputElement>('input[name="email"]')!;
const button = (text: string) =>
    [...document.querySelectorAll<HTMLButtonElement>('button')].find((b) =>
        b.textContent?.trim().startsWith(text),
    );
const type = (value: string) => {
    field().value = value;
    field().dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
};

describe('My account', () => {
    it('shows the notice about held mail only while mail is held', async () => {
        await render(Index, indexProps());
        expect(document.getElementById('h-mail-hold')).toBeNull();

        void unmount(app!);
        document.body.innerHTML = '';
        await render(Index, indexProps({ mailHold: { releasable: true } }));
        expect(document.getElementById('h-mail-hold')).not.toBeNull();
    });

    it('sends a first address to /account/email and empties the field after success', async () => {
        await render(Index, indexProps());

        expect(button('account.email.save')?.disabled).toBe(true);
        type(' alice@example.org ');
        button('account.email.save')!.click();

        // An email input drops the spaces around its value (HTML).
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/account/email',
            { email: 'alice@example.org' },
            expect.objectContaining({ preserveScroll: true }),
        );
        inertia.router.put.mock.calls[0][2].onSuccess();
        inertia.router.put.mock.calls[0][2].onFinish();
        flushSync();
        expect(field().value).toBe('');
    });

    it('says at the field that a change of the address lacks a confirmation', async () => {
        // As AccountController answers it: the same message under both names.
        await render(Index, indexProps(), {
            errors: { confirmation: 'confirm again', email: 'confirm again' },
        });

        expect(field().getAttribute('aria-invalid')).toBe('true');
        expect(document.body.textContent?.split('confirm again')).toHaveLength(
            2,
        );
    });

    it('offers the provider address as a suggestion and sends it as it is', async () => {
        await render(
            Index,
            indexProps({
                suggestion: 'me@idp.example.net',
                identities: [
                    {
                        id: 1,
                        method: 'oidc',
                        provider_key: 'example',
                        name: 'Example',
                        email: 'me@idp.example.net',
                    },
                ],
            }),
        );

        button('account.email.use_suggestion')!.click();
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/account/email',
            { email: 'me@idp.example.net' },
            expect.anything(),
        );
        expect(document.body.textContent).toContain('Example');
    });

    it('locks the field and says why when addresses are switched off', async () => {
        await render(
            Index,
            indexProps({
                email: {
                    ...noEmail,
                    entry: { allowed: false, reason: 'no_transport' },
                },
            }),
        );

        expect(field().disabled).toBe(true);
        expect(document.getElementById('email-locked')?.textContent).toBe(
            'account.email.disabled.no_transport',
        );
        expect(button('account.email.use_suggestion')).toBeUndefined();
    });

    it('says the mail account needs a new sign-in instead of "no mail"', async () => {
        await render(
            Index,
            indexProps({
                email: {
                    ...noEmail,
                    entry: { allowed: false, reason: 'reauth_required' },
                },
            }),
        );

        expect(field().disabled).toBe(true);
        expect(document.getElementById('email-locked')?.textContent).toBe(
            'account.email.disabled.reauth_required',
        );
    });

    it('lets a confirmed address be changed', async () => {
        await render(
            Index,
            indexProps({
                email: { ...noEmail, confirmed: 'alice@example.org' },
            }),
        );

        expect(field().disabled).toBe(false);
        expect(document.getElementById('email-locked')).toBeNull();
        expect(document.body.textContent).toContain('alice@example.org');
    });

    it('shows the waiting address and sends the link again', async () => {
        await render(
            Index,
            indexProps({
                email: {
                    ...noEmail,
                    pending: 'next@example.org',
                    pending_until: '2026-11-28T10:00:00+00:00',
                },
            }),
        );

        expect(document.body.textContent).toContain('next@example.org');
        button('account.email.resend')!.click();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/account/email/resend',
            {},
            expect.anything(),
        );
        expect(button('account.email.release')).toBeUndefined();
    });

    it.each(['check', 'delivery', 'key', 'no_key', 'unknown'])(
        'says that the link could not be sent (%s) and offers to send it again',
        async (undelivered) => {
            await render(
                Index,
                indexProps({
                    email: {
                        ...noEmail,
                        pending: 'next@example.org',
                        pending_until: '2026-11-28T10:00:00+00:00',
                        undelivered,
                    },
                }),
            );

            expect(
                document.querySelector('[role="alert"]')?.textContent,
            ).toContain(`account.email.undelivered.${undelivered}`);
            expect(button('account.email.resend')).toBeDefined();
        },
    );

    it('shows the field error and the recent activity with a link to all of it', async () => {
        await render(
            Index,
            indexProps({
                activity: [entry(1), entry(2, 'email.claim_rejected')],
            }),
            {
                errors: { email: 'taken' },
            },
        );

        expect(document.body.textContent).toContain('taken');
        expect(document.querySelectorAll('.tr-activity-row')).toHaveLength(2);
        expect(
            document.querySelector('a[href$="/account/activity"]'),
        ).not.toBeNull();
        expect(document.querySelector('.tr-tag--bad')?.textContent).toBe(
            'audit.outcome.denied',
        );
    });

    it('warns when the stored key no longer encrypts, and only then', async () => {
        await render(
            Index,
            indexProps({
                pgp: { fingerprint: 'ABCD1234ABCD1234', state: 'expired' },
            }),
        );
        expect(document.getElementById('pgp-state')?.textContent).toBe(
            'account.pgp.state.expired',
        );
        expect(document.getElementById('pgp-state')?.getAttribute('role')).toBe(
            'alert',
        );
        void unmount(app!);

        await render(
            Index,
            indexProps({
                pgp: {
                    fingerprint: 'ABCD1234ABCD1234',
                    state: 'no_encryption_key',
                },
            }),
        );
        expect(document.getElementById('pgp-state')?.textContent).toBe(
            'account.pgp.state.unusable',
        );
        void unmount(app!);

        await render(
            Index,
            indexProps({
                pgp: { fingerprint: 'ABCD1234ABCD1234', state: 'usable' },
            }),
        );
        expect(document.getElementById('pgp-state')).toBeNull();
    });

    it('names every kind of sign-in in words, never by its technical key', async () => {
        const identities = [
            ['passkey', 'local', null],
            ['password', 'local', null],
            ['plex', 'plex', null],
            ['header', 'header:remote-user-id', null],
            ['oidc', 'oidc:1', 'Home'],
            ['oidc', 'oidc:2', null],
        ].map(([method, provider_key, name], id) => ({
            id,
            method,
            provider_key,
            name,
            email: null,
        }));
        await render(Index, indexProps({ identities }));

        expect(
            [...document.querySelectorAll('#h-identities ~ ul .tr-tag')].map(
                (tag) => tag.textContent,
            ),
        ).toEqual([
            'identities.method.passkey',
            'identities.method.password',
            'identities.method.plex',
            'identities.method.header',
            'Home',
            'account.ways.removed_provider',
        ]);
    });

    it('keeps worst-case data inside the page: a 254-character address, unicode, many identities', async () => {
        const long = `${'a'.repeat(64)}@${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(57)}.test`;
        await render(
            Index,
            indexProps({
                account: { username: 'x', display_name: 'Jérôme 山田 🙂' },
                email: { ...noEmail, confirmed: long },
                identities: Array.from({ length: 12 }, (_, i) => ({
                    id: i,
                    method: 'oidc',
                    provider_key: `p${i}`,
                    email: `j\u00e9r\u00f4me${i}@b\u00fccher.test`,
                })),
                security: { passkeys: 9999, two_factor: true },
            }),
            { translations: { 'account.lead': ':name, :username' } },
        );

        expect(document.querySelector('.tr-email-address')?.textContent).toBe(
            long,
        );
        expect(document.querySelectorAll('#h-identities ~ ul li')).toHaveLength(
            12,
        );
        expect(document.body.textContent).toContain('Jérôme 山田 🙂');
    });
});

describe('My activity', () => {
    it('lists the entries, or the empty state', async () => {
        await render(Activity, { entries: [entry(1)] });
        expect(document.querySelectorAll('.tr-activity-row')).toHaveLength(1);
        void unmount(app!);
        app = undefined;
        document.body.innerHTML = '';

        await render(Activity, { entries: [] });
        expect(document.body.textContent).toContain(
            'account.activity.empty.title',
        );
    });
});

describe('User detail', () => {
    const allowed = {
        role: null,
        email: null,
        lock: null,
        remove: null,
        recover: null,
        reset: null,
    };
    const props = (over: Record<string, unknown> = {}) => ({
        account: {
            id: 7,
            username: 'bob',
            display_name: 'Bob',
            role: 'user',
            locked_at: null,
            self: false,
        },
        actions: allowed,
        email: {
            ...noEmail,
            confirmed: 'old@example.org',
            pending: 'new@example.org',
            pending_until: '2026-11-28T10:00:00+00:00',
        },
        identities: [
            {
                id: 1,
                method: 'plex',
                provider_key: 'plex',
                provider_email: null,
                usable: true,
            },
        ],
        usable: { password: true, passkey: true },
        entries: [],
        mfa: {
            required: false,
            everybody: false,
            totp_at: null,
            passkeys: [],
            recovery: { remaining: 0, exists: false, total: 10 },
        },
        ...over,
    });

    it('reads the account again after a factor reset, so that the advice to reset goes', async () => {
        await render(
            UserDetail,
            props({
                mfa: {
                    required: false,
                    everybody: false,
                    totp_at: '2026-11-12T10:00:00Z',
                    passkeys: [],
                    recovery: { remaining: 9, exists: true, total: 10 },
                },
            }),
            { permissions: ['users.manage'] },
        );
        button('users.mfa.reset')!.click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();

        await vi.waitFor(() =>
            expect(inertia.router.reload).toHaveBeenCalledOnce(),
        );
        expect(inertia.router.reload.mock.calls[0][0].only).toEqual(
            expect.arrayContaining(['account', 'mfa', 'entries', 'links']),
        );
    });

    it('says that mail to the account is held back, and only then', async () => {
        await render(UserDetail, props(), { permissions: ['users.view'] });
        expect(document.body.textContent).not.toContain(
            'users.detail.mail_held',
        );

        void unmount(app!);
        document.body.innerHTML = '';
        await render(UserDetail, props({ mailHold: { releasable: true } }), {
            permissions: ['users.view'],
        });
        expect(document.body.textContent).toContain('users.detail.mail_held');

        void unmount(app!);
        document.body.innerHTML = '';
        await render(UserDetail, props({ mailHold: { releasable: false } }), {
            permissions: ['users.view'],
        });
        expect(document.body.textContent).toContain(
            'users.detail.mail_held_key_only',
        );
    });

    it.each(['switched_off', 'no_transport', 'reauth_required'])(
        'has no address field where none can be entered (%s), says where to change that, and can still free a reservation',
        async (reason) => {
            await render(
                UserDetail,
                props({
                    email: {
                        confirmed: null,
                        pending: 'new@example.org',
                        pending_until: '2026-11-28T10:00:00+00:00',
                        entry: { allowed: false, reason },
                    },
                }),
                { permissions: ['users.manage'] },
            );

            expect(document.querySelector('input[name="email"]')).toBeNull();
            expect(button('users.detail.email_save')).toBeUndefined();
            expect(button('account.email.release')).toBeDefined();
            expect(document.body.textContent).toContain(
                `users.detail.email_disabled.${reason}`,
            );
        },
    );

    it('speaks of the account, not of the reader, about an address that waits for its link', async () => {
        await render(
            UserDetail,
            props({
                email: {
                    ...noEmail,
                    pending: 'new@example.org',
                    pending_until: '2026-11-28T10:00:00+00:00',
                },
            }),
            { permissions: ['users.manage'] },
        );

        expect(document.body.textContent).toContain(
            'users.detail.email_pending_hint',
        );
        expect(document.body.textContent).not.toContain(
            'account.email.pending_hint',
        );
    });

    it('speaks of the account, not of the reader, about a link that did not go out', async () => {
        await render(
            UserDetail,
            props({
                email: {
                    ...noEmail,
                    pending: 'new@example.org',
                    pending_until: '2026-11-28T10:00:00+00:00',
                    undelivered: 'key',
                },
            }),
            { permissions: ['users.manage'] },
        );

        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'users.detail.email_undelivered.key',
        );
    });

    it.each([
        ['old@example.org', 1],
        [null, 0],
    ])(
        'offers to mail a recovery invitation only to a confirmed address (%s)',
        async (confirmed, boxes) => {
            await render(
                UserDetail,
                props({ email: { ...noEmail, confirmed } }),
                { permissions: ['users.manage', 'invitations.create'] },
            );

            expect(
                document.querySelectorAll(
                    '.tr-danger-zone input[type="checkbox"]',
                ),
            ).toHaveLength(boxes);
        },
    );

    it('does not call a way active that is switched off', async () => {
        await render(
            UserDetail,
            props({
                account: {
                    id: 7,
                    username: 'bob',
                    display_name: 'Bob',
                    role: 'user',
                    locked_at: null,
                    self: false,
                    password: true,
                },
                identities: [
                    {
                        id: 1,
                        method: 'plex',
                        provider_key: 'plex',
                        provider_email: null,
                        usable: false,
                    },
                ],
                usable: { password: false, passkey: true },
            }),
        );

        const tags = [...document.querySelectorAll('.tr-way .tr-tag')];
        expect(
            tags.filter((tag) => tag.textContent === 'users.ways.disabled'),
        ).toHaveLength(2);
        expect(document.querySelectorAll('.tr-way .tr-tag--ok')).toHaveLength(
            0,
        );
    });

    it('sends the address for the account and frees its reservation', async () => {
        await render(UserDetail, props(), {
            permissions: ['users.view', 'users.manage'],
        });

        type('bob@example.org');
        button('users.detail.email_save')!.click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledWith(
                '/users/7/email',
                { email: 'bob@example.org' },
                expect.anything(),
            ),
        );
        // An address for an account only after a fresh confirmation (ADR-0030).
        expect(ensureConfirmed).toHaveBeenCalledWith(
            'account_email',
            'confirmation.action.account_email',
        );

        button('account.email.release')!.click();
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/users/7/email/pending',
            expect.anything(),
        );
        expect(document.body.textContent).toContain(
            'users.detail.entries_empty',
        );
        expect(document.body.textContent).toContain('roles.name.user');
    });

    it('saves the chosen role of the account', async () => {
        await render(UserDetail, props({ roles: ['operator', 'user'] }), {
            permissions: ['users.manage'],
        });

        const save = button('users.save_role')!;
        expect(save.disabled).toBe(true);
        const select =
            document.querySelector<HTMLSelectElement>('#role-select')!;
        select.value = 'operator';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        flushSync();
        save.click();
        await new Promise((resolve) => setTimeout(resolve));

        expect(inertia.router.put).toHaveBeenCalledWith(
            '/users/7/role',
            { role: 'operator' },
            expect.anything(),
        );
    });

    it('changes no role when the confirmation is cancelled', async () => {
        const confirm = vi.fn(() => Promise.resolve(false));
        await render(
            UserDetail,
            props({ roles: ['operator', 'user'], confirm }),
            { permissions: ['users.manage'] },
        );
        const select =
            document.querySelector<HTMLSelectElement>('#role-select')!;
        select.value = 'operator';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        flushSync();
        button('users.save_role')!.click();
        await new Promise((resolve) => setTimeout(resolve));

        expect(confirm).toHaveBeenCalledWith(
            'change_role',
            'confirmation.action.change_role',
        );
        expect(inertia.router.put).not.toHaveBeenCalled();
    });

    it('locks only after a question in the danger zone, and can be cancelled', async () => {
        await render(UserDetail, props(), { permissions: ['users.manage'] });

        button('users.lock')!.click();
        flushSync();
        expect(inertia.router.post).not.toHaveBeenCalled();
        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'users.detail.lock_ask',
        );

        button('common.cancel')!.click();
        flushSync();
        expect(document.querySelector('[role="alert"]')).toBeNull();

        button('users.lock')!.click();
        flushSync();
        document
            .querySelector<HTMLButtonElement>(
                '[role="alert"] .tr-button--danger',
            )!
            .click();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/users/7/lock',
            {},
            expect.anything(),
        );
    });

    it('unlocks a locked account at once, and offers no lock for the own account', async () => {
        await render(
            UserDetail,
            props({
                account: {
                    id: 7,
                    username: 'bob',
                    display_name: 'Bob',
                    role: 'user',
                    locked_at: '2026-01-01',
                    self: false,
                },
            }),
            {
                permissions: ['users.manage'],
                errors: { lock: 'last operator' },
            },
        );

        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'last operator',
        );
        button('users.unlock')!.click();
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/users/7/lock',
            expect.anything(),
        );

        void unmount(app!);
        document.body.innerHTML = '';
        await render(
            UserDetail,
            props({
                account: {
                    id: 7,
                    username: 'bob',
                    display_name: 'Bob',
                    role: 'user',
                    locked_at: null,
                    self: true,
                },
            }),
            { permissions: ['users.manage'] },
        );
        expect(button('users.lock')).toBeUndefined();
        expect(document.querySelector('#h-danger')).toBeNull();
    });

    it('names an account without a role and without a display name, lists its entries, and keeps the role save inert', async () => {
        await render(
            UserDetail,
            props({
                account: {
                    id: 7,
                    username: 'bob',
                    display_name: '',
                    role: null,
                    locked_at: null,
                    self: false,
                },
                roles: ['helper'],
                identities: [],
                entries: [
                    {
                        id: 1,
                        at: '2026-01-01T10:00:00+00:00',
                        who: 'Alice',
                        source: 'ui',
                        action: 'user.lock',
                        subject: 'bob',
                        outcome: 'denied',
                    },
                ],
            }),
            { permissions: ['users.manage'], errors: { role: 'refused' } },
        );

        expect(document.querySelector('h1')?.textContent).toBe('bob');
        expect(document.body.textContent).toContain('users.no_role');
        expect(document.body.textContent).toContain('users.ways.not_connected');
        expect(document.body.textContent).toContain('refused');
        expect(document.body.textContent).toContain(
            'Alice · audit.source.ui · bob',
        );
        expect(button('users.save_role')!.disabled).toBe(true);
        expect(
            document
                .querySelector('[aria-label="users.lock"]')
                ?.textContent?.trim(),
        ).toBe('users.lock_short');
    });

    it('takes a refusal of the role or the lock away as soon as the person does something else, and shows the next one again', async () => {
        await render(UserDetail, props({ roles: ['operator', 'user'] }), {
            permissions: ['users.manage'],
            errors: { role: 'refused role', lock: 'refused lock' },
        });
        expect(document.body.textContent).toContain('refused role');
        expect(document.body.textContent).toContain('refused lock');

        // Another role chosen: the message about the old choice goes.
        const select =
            document.querySelector<HTMLSelectElement>('#role-select')!;
        select.value = 'operator';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        flushSync();
        expect(document.body.textContent).not.toContain('refused role');

        // The lock question opened again: the old refusal goes.
        button('users.lock')!.click();
        flushSync();
        expect(document.body.textContent).not.toContain('refused lock');

        // A new request is answered again, with its own message.
        button('users.save_role')!.click();
        flushSync();
        expect(document.body.textContent).toContain('refused role');
    });

    it('is read-only without users.manage', async () => {
        await render(
            UserDetail,
            props({
                account: {
                    id: 7,
                    username: 'bob',
                    display_name: '',
                    role: null,
                    locked_at: '2026-01-01',
                    self: false,
                },
                actions: null,
            }),
            {
                permissions: ['users.view'],
            },
        );

        expect(document.querySelector('input[name="email"]')).toBeNull();
        expect(document.body.textContent).toContain('users.detail.read_only');
        expect(document.querySelector('#h-danger')).toBeNull();
        expect(document.querySelector('#role-select')).toBeNull();
        expect(button('account.email.release')).toBeUndefined();
        expect(document.querySelector('h1')?.textContent).toBe('bob');
        expect(document.body.textContent).toContain('users.detail.locked');
    });

    const account = (over: Record<string, unknown> = {}) => ({
        id: 7,
        username: 'bob',
        display_name: 'Bob',
        role: 'user',
        locked_at: null,
        self: false,
        password: true,
        invited_at: '2026-11-12T10:00:00+00:00',
        ...over,
    });
    const removal = {
        invitations: 2,
        grants: 1,
        passkeys: 0,
        api_accesses: 3,
    };

    it('keeps the spaces around the separator of the invited and recovered dates', async () => {
        await render(
            UserDetail,
            props({
                account: account({ recovered_at: '2026-11-20T10:00:00+00:00' }),
            }),
            { permissions: ['users.view'] },
        );

        expect(
            document
                .querySelector('.tr-lead')
                ?.textContent?.replace(/\s+/g, ' '),
        ).toContain('· users.detail.invited · users.detail.recovered');
        expect(
            document
                .querySelector('.tr-lead')
                ?.textContent?.replace(/\s+/g, ' '),
        ).toContain('users.detail.username ·');
    });

    it('shows the shares and the log only when the server sends them, with the way to manage them', async () => {
        await render(
            UserDetail,
            props({ account: account(), entries: null, shares: null }),
            { permissions: ['users.view'] },
        );
        expect(document.querySelector('#h-shares')).toBeNull();
        expect(document.querySelector('#h-entries')).toBeNull();

        void unmount(app!);
        document.body.innerHTML = '';
        const shares = {
            sees: 'rules',
            truncated: true,
            rules: [
                {
                    share_id: 3,
                    share: 'films',
                    path: 'old',
                    default: true,
                    folders: 12,
                },
            ],
        };
        await render(
            UserDetail,
            props({ account: account(), entries: [], shares }),
            {
                permissions: ['grants.manage', 'shares.manage', 'audit.view'],
            },
        );
        const links = [...document.querySelectorAll('a')].map((a) =>
            a.getAttribute('href')?.replace(window.location.origin, ''),
        );
        expect(links).toContain('/media-shares');
        expect(links).toContain('/media-shares/3/grants');
        expect(links).toContain('/audit?who=account:7&period=30d');
        expect(document.body.textContent).toContain(
            'users.detail.shares_default',
        );
        expect(document.body.textContent).toContain(
            'users.detail.shares_truncated',
        );
    });

    it.each([
        ['everything', 'users.detail.shares_all'],
        ['nothing', 'users.detail.shares_none'],
        ['rules', 'users.detail.shares_empty'],
    ])(
        'says why no rule is listed when the account sees %s',
        async (sees, text) => {
            await render(
                UserDetail,
                props({
                    account: account(),
                    shares: { sees, truncated: false, rules: [] },
                }),
            );
            expect(document.body.textContent).toContain(text);
        },
    );

    it('offers the removal behind a question that counts what goes, and neither lock nor removal for the last operator', async () => {
        await render(UserDetail, props({ account: account(), removal }), {
            permissions: ['users.manage'],
            errors: { remove: 'refused removal' },
        });
        expect(document.body.textContent).not.toContain(
            'users.detail.last_operator',
        );
        expect(document.body.textContent).toContain('refused removal');
        button('users.remove.button')!.click();
        flushSync();
        const dialog = document.querySelector('[role="dialog"]')!;
        expect(dialog.textContent).toContain('users.remove.invitations');
        expect(dialog.textContent).toContain('users.remove.final');
        expect(inertia.router.delete).not.toHaveBeenCalled();

        void unmount(app!);
        document.body.innerHTML = '';
        await render(
            UserDetail,
            props({
                account: account(),
                removal: null,
                actions: {
                    ...allowed,
                    role: 'last_operator',
                    lock: 'last_operator',
                    remove: 'last_operator',
                },
            }),
            { permissions: ['users.manage'] },
        );
        expect(button('users.remove.button')).toBeUndefined();
        expect(button('users.lock_short')).toBeUndefined();
        expect(document.body.textContent).toContain(
            'users.detail.last_operator',
        );
    });

    const sentences = () =>
        [...document.querySelectorAll('[role="note"]')].map((note) =>
            note.textContent?.trim(),
        );
    const factors = {
        required: false,
        everybody: false,
        totp_at: '2026-01-01T10:00:00+00:00',
        passkeys: [],
        recovery: { remaining: 0, exists: false, total: 10 },
    };

    it('offers nothing but the reason on an account with permissions the person lacks', async () => {
        await render(
            UserDetail,
            props({
                account: account(),
                mfa: factors,
                removal: null,
                roles: ['operator'],
                actions: {
                    role: 'permissions',
                    email: 'permissions',
                    lock: 'permissions',
                    remove: 'permissions',
                    recover: 'permissions',
                    reset: 'permissions',
                },
            }),
            { permissions: ['users.manage', 'invitations.create'] },
        );

        expect(document.querySelector('#role-select')).toBeNull();
        expect(document.querySelector('input[name="email"]')).toBeNull();
        for (const name of [
            'users.save_role',
            'users.lock_short',
            'users.mfa.reset',
            'users.detail.email_save',
            'account.email.release',
            'users.remove.button',
        ]) {
            expect(button(name), name).toBeUndefined();
        }
        expect(
            document.querySelector('.tr-danger-zone input[type="checkbox"]'),
        ).toBeNull();
        // Role, second factor, danger zone; the contact section says it where it says why a field is locked.
        expect(sentences()).toEqual(
            Array(3).fill('users.detail.blocked.permissions'),
        );
        expect(document.body.textContent).not.toContain(
            'users.detail.methods_hint',
        );
    });

    it('says why there is no recovery invitation and no factor reset without the right to invite, and keeps the rest', async () => {
        await render(
            UserDetail,
            props({
                account: account(),
                mfa: factors,
                removal,
                roles: ['user'],
                actions: {
                    ...allowed,
                    recover: 'invitations',
                    reset: 'invitations',
                },
            }),
            { permissions: ['users.manage'] },
        );

        expect(button('users.mfa.reset')).toBeUndefined();
        expect(
            document.querySelector('.tr-danger-zone input[type="checkbox"]'),
        ).toBeNull();
        expect(sentences()).toEqual(['users.detail.blocked.invitations']);
        expect(
            document.querySelector('.tr-danger-zone')?.textContent,
        ).toContain('users.detail.blocked.invitations');
        expect(button('users.save_role')).toBeDefined();
        expect(button('users.lock_short')).toBeDefined();
        expect(button('users.remove.button')).toBeDefined();
    });

    it('says on the own account where the own factor is changed, and why the last operator keeps the role', async () => {
        await render(
            UserDetail,
            props({
                account: account({ self: true }),
                mfa: factors,
                removal: null,
                actions: {
                    ...allowed,
                    role: 'last_operator',
                    lock: 'self',
                    remove: 'self',
                    recover: 'self',
                    reset: 'self',
                },
            }),
            { permissions: ['users.manage', 'invitations.create'] },
        );

        expect(document.querySelector('#role-select')).toBeNull();
        expect(button('users.mfa.reset')).toBeUndefined();
        expect(sentences()).toEqual([
            'users.detail.blocked.last_operator',
            'users.detail.blocked.self',
        ]);
    });

    it('removes only after a fresh confirmation', async () => {
        const confirm = vi
            .fn()
            .mockResolvedValueOnce(false)
            .mockResolvedValue(true);
        await render(RemoveAccount, {
            userId: 7,
            name: 'Bob',
            username: 'bob',
            preview: removal,
            confirm,
        });
        const press = async (): Promise<void> => {
            button('users.remove.button')!.click();
            flushSync();
            button('users.remove.confirm')!.click();
            await tick();
            await Promise.resolve();
            flushSync();
        };

        await press();
        expect(confirm).toHaveBeenCalledWith(
            'remove_account',
            'confirmation.action.remove_account',
        );
        expect(inertia.router.delete).not.toHaveBeenCalled();

        await press();
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/users/7',
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});

describe('Confirm email', () => {
    it('reads the token from the fragment and uses it only when the button is pressed', async () => {
        window.location.hash = '#abc%2Fdef';
        await render(ConfirmEmail, {});
        expect(inertia.router.post).not.toHaveBeenCalled();

        button('account.confirm.button')!.click();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/email/confirm',
            { token: 'abc/def' },
            expect.anything(),
        );
        inertia.router.post.mock.calls[0][2].onFinish();
    });

    it('takes the token out of the address bar once it is read', async () => {
        window.history.replaceState(null, '', '/email/confirm?x=1#abc');
        await render(ConfirmEmail, {});
        expect(window.location.hash).toBe('');
        expect(window.location.pathname + window.location.search).toBe(
            '/email/confirm?x=1',
        );

        button('account.confirm.button')!.click();
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/email/confirm',
            { token: 'abc' },
            expect.anything(),
        );
    });

    it('says the link is not valid when the fragment is broken', async () => {
        window.location.hash = '#%E0%A4%A';
        await render(ConfirmEmail, {});
        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'account.email.link_invalid',
        );
        expect(button('account.confirm.button')?.disabled).toBe(true);
        expect(window.location.hash).toBe('');
    });

    // Also a page loaded again after the token was read: the link is still good.
    it('asks to open the link again when the fragment is missing', async () => {
        window.location.hash = '';
        await render(ConfirmEmail, {});
        expect(document.querySelector('[role="alert"]')).toBeNull();
        expect(document.querySelector('[role="status"]')?.textContent).toBe(
            'account.confirm.open_again',
        );
        expect(button('account.confirm.button')?.disabled).toBe(true);
    });

    it('shows why a link is refused', async () => {
        window.location.hash = '#t';
        await render(ConfirmEmail, {}, { errors: { token: 'not valid' } });
        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'not valid',
        );
    });
});
