// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import de from '../../../../lang/de.json';
import en from '../../../../lang/en.json';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
    router: { delete: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));
const mfa = vi.hoisted(() => ({
    removeTotp: vi.fn(async () => ({ ok: true, message: '' })),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@/lib/mfa', () => mfa);

const { default: SignInReview } = await import('./SignInReview.svelte');

let app: ReturnType<typeof mount> | undefined;

const entry = (kind: string, id: number | null, name: string | null) => ({
    kind,
    id,
    method: kind === 'identity' ? 'plex' : null,
    name,
    created_at: '2026-01-02T10:00:00+00:00',
    last_used_at: null,
});
const entries = [
    entry('passkey', 4, 'Old phone'),
    entry('totp', null, null),
    entry('identity', 9, null),
];

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    await tick();
    flushSync();
};

function render(list: unknown[] = entries, answer?: unknown): void {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(SignInReview as Component<Record<string, unknown>>, {
        target: document.body,
        props: { entries: list, ...(answer ? { answer } : {}) },
    });
    flushSync();
}

const buttons = () => [...document.querySelectorAll('button')];
const removeButtons = () =>
    buttons().filter((b) => b.textContent?.trim() === 'account.review.remove');
const known = () =>
    buttons().find((b) => b.textContent?.trim() === 'account.review.known')!;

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
    it('is not there with nothing to look at', () => {
        render([]);

        expect(document.querySelector('section')).toBeNull();
    });

    it('removes each entry through its own route, after its confirmation', async () => {
        render();
        const [passkey, totp, identity] = removeButtons();

        passkey.click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'remove_passkey',
            'confirmation.action.remove_passkey',
        );
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/user/passkeys/4',
            expect.objectContaining({ preserveScroll: true }),
        );
        inertia.router.delete.mock.calls[0][1].onFinish();
        flushSync();

        identity.click();
        await settle();
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/account/identities/9',
            expect.anything(),
        );
        inertia.router.delete.mock.calls[1][1].onFinish();
        flushSync();

        totp.click();
        await settle();
        expect(mfa.removeTotp).toHaveBeenCalled();
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['review', 'security', 'ways'],
        });
    });

    it('removes nothing without the confirmation', async () => {
        render();
        confirmation.ensureConfirmed.mockResolvedValue(false);

        for (const button of removeButtons()) {
            button.click();
        }
        await settle();

        expect(inertia.router.delete).not.toHaveBeenCalled();
        expect(mfa.removeTotp).not.toHaveBeenCalled();
    });

    it('says so when a removal is refused or does not get through', async () => {
        render();
        removeButtons()[0].click();
        await settle();

        inertia.router.delete.mock.calls[0][1].onError({});
        flushSync();
        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'account.review.remove_failed',
        );

        mfa.removeTotp.mockResolvedValueOnce({ ok: false, message: 'no' });
        inertia.router.delete.mock.calls[0][1].onFinish();
        flushSync();
        removeButtons()[1].click();
        await settle();
        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'no',
        );
    });

    it('sends an address to its field and removes a key through its route', async () => {
        const field = document.createElement('input');
        field.name = 'email';
        render([
            entry('email', null, 'alice@example.org'),
            entry('pgp', null, 'ABCD1234ABCD1234ABCD1234ABCD1234ABCD1234'),
        ]);
        document.body.append(field);
        const change = buttons().find(
            (b) => b.textContent?.trim() === 'account.review.change',
        )!;

        change.click();
        await settle();
        expect(document.activeElement).toBe(field);
        expect(inertia.router.delete).not.toHaveBeenCalled();

        removeButtons()[0].click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'pgp_key',
            'confirmation.action.pgp_key_remove',
        );
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/account/pgp-key',
            expect.anything(),
        );
    });

    it('removes the password and makes new codes through their routes', async () => {
        render([entry('password', null, null), entry('codes', null, '7')]);

        removeButtons()[0].click();
        await settle();
        expect(inertia.router.delete).toHaveBeenLastCalledWith(
            '/settings/password',
            expect.anything(),
        );
        inertia.router.delete.mock.calls[0][1].onFinish();
        flushSync();

        buttons()
            .find((b) => b.textContent?.trim() === 'account.review.new_codes')!
            .click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'regenerate_recovery_codes',
            'confirmation.action.regenerate_recovery_codes',
        );
        expect(inertia.router.post).toHaveBeenLastCalledWith(
            '/account/recovery-codes',
            {},
            expect.anything(),
        );
    });

    it('sends an API token to the token page, where revoking has its own dialog', () => {
        render([entry('token', 3, 'script')]);

        expect(
            document.querySelector('a[href="/tokens"]')?.textContent?.trim(),
        ).toBe('account.review.manage');
        expect(removeButtons().filter((b) => !b.hidden)).toHaveLength(0);
    });

    it('names a failed removal of the password and of new codes', async () => {
        render([entry('password', null, null), entry('codes', null, '7')]);

        removeButtons()[0].click();
        await settle();
        inertia.router.delete.mock.calls[0][1].onError({ password: 'kept' });
        inertia.router.delete.mock.calls[0][1].onFinish();
        flushSync();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();

        buttons()
            .find((b) => b.textContent?.trim() === 'account.review.new_codes')!
            .click();
        await settle();
        inertia.router.post.mock.calls[0][2].onError({});
        inertia.router.post.mock.calls[0][2].onFinish();
        flushSync();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();
    });

    it('only says to set up a factor first where the session has none that counts', () => {
        render(entries, { state: 'factor', ways: ['oidc', 'passkey'] });

        expect(buttons()).toHaveLength(0);
        expect(document.querySelector('section')?.textContent).toContain(
            'account.review.',
        );
    });

    it('offers nothing to a session that cannot answer, and says what can', () => {
        render(entries, { state: 'sign_in', ways: ['password'] });

        expect(buttons()).toHaveLength(0);
        expect(document.querySelector('section')?.textContent).toContain(
            'account.review.sign_in',
        );
    });

    it.each([en, de])(
        'fills every placeholder of the shipped texts',
        (translations) => {
            inertia.page.props = { translations, errors: {} };
            app = mount(SignInReview as Component<Record<string, unknown>>, {
                target: document.body,
                props: {
                    entries: [
                        entry('passkey', 4, 'Old phone'),
                        entry('identity', 9, 'Company'),
                        entry('email', null, 'alice@example.org'),
                        entry('pgp', null, 'ABCD1234ABCD1234'),
                        entry('codes', null, '7'),
                    ],
                    answer: { state: 'sign_in', ways: ['password'] },
                },
            });
            flushSync();

            const text = document.querySelector('section')!.textContent!;
            expect(text).not.toMatch(/[{}]|:[a-z]+\b/);
            expect(text).toContain('alice@example.org');
            expect(text).toContain('7');
        },
    );

    it('goes when the person knows all of them', async () => {
        render();

        known().click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'sign_in_review',
            'confirmation.action.sign_in_review',
        );
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/account/sign-in-review',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
