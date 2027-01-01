// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
    router: { put: vi.fn(), delete: vi.fn() },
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

const { default: PgpKey } = await import('./PgpKey.svelte');

// Plainly made up: only the armor lines count for the page.
const KEY =
    '-----BEGIN PGP PUBLIC KEY BLOCK-----\nexample\n-----END PGP PUBLIC KEY BLOCK-----';
const FINGERPRINT = '0123456789ABCDEF0123456789ABCDEF01234567';

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    await tick();
    flushSync();
};

async function render(
    props: { fingerprint: string | null; status?: string | null },
    errors: Record<string, string> = {},
): Promise<void> {
    inertia.page.props = { translations: {}, errors };
    app = mount(PgpKey as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

function button(text: string): HTMLButtonElement {
    const found = [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === text,
    );
    if (!found) {
        throw new Error(`no button ${text}`);
    }

    return found;
}

const field = () => document.querySelector<HTMLTextAreaElement>('#pgp-key')!;

function type(value: string): void {
    field().value = value;
    field().dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.put.mockReset();
    inertia.router.delete.mockReset();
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

describe('the PGP key of an account', () => {
    it('without a key offers only the field, and saves only what can be a key', async () => {
        await render({ fingerprint: null });
        expect(document.querySelector('dl')).toBeNull();
        expect(document.body.textContent).toContain('account.pgp.field');

        type('hello');
        expect(button('account.pgp.save').disabled).toBe(true);
        type(KEY);
        expect(button('account.pgp.save').disabled).toBe(false);
        field().form!.requestSubmit();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'pgp_key',
            'confirmation.action.pgp_key',
        );
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/account/pgp-key',
            { pgp_public_key: KEY },
            expect.anything(),
        );
        expect(button('account.pgp.save').disabled).toBe(true);
        const options = inertia.router.put.mock.calls[0][2];
        options.onSuccess();
        options.onFinish();
        flushSync();
        expect(field().value).toBe('');
    });

    it('sends nothing when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render({ fingerprint: FINGERPRINT });
        type(KEY);
        field().form!.requestSubmit();
        await settle();
        button('account.pgp.remove').click();
        flushSync();
        button('account.pgp.remove_confirm').click();
        await settle();

        expect(inertia.router.put).not.toHaveBeenCalled();
        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('shows the fingerprint in groups of four', async () => {
        await render({ fingerprint: FINGERPRINT, status: 'usable' });

        expect(document.querySelector('.tr-fingerprint')?.textContent).toBe(
            '0123 4567 89AB CDEF 0123 4567 89AB CDEF 0123 4567',
        );
        expect(document.querySelector('#pgp-state')).toBeNull();
        expect(document.body.textContent).toContain('account.pgp.replace');
    });

    it.each([
        ['expired', 'account.pgp.state.expired'],
        ['revoked', 'account.pgp.state.revoked'],
        ['broken', 'account.pgp.state.unusable'],
    ])(
        'warns that a key that is %s no longer encrypts',
        async (status, text) => {
            await render({ fingerprint: FINGERPRINT, status });

            expect(document.querySelector('#pgp-state')?.textContent).toBe(
                text,
            );
        },
    );

    it('offers to remove or replace a stored key that has not been checked yet', async () => {
        await render({ fingerprint: null, status: 'unchecked' });

        expect(document.querySelector('dl')).toBeNull();
        expect(document.querySelector('#pgp-state')?.textContent?.trim()).toBe(
            'account.pgp.state.unchecked',
        );
        expect(document.querySelector('[role="alert"]')).toBeNull();
        expect(button('account.pgp.remove')).toBeDefined();
        expect(document.body.textContent).toContain('account.pgp.replace');
    });

    it('keeps the focus on the question, the way back and the field after removing', async () => {
        await render({ fingerprint: FINGERPRINT });
        const focused = () => document.activeElement?.textContent?.trim();

        button('account.pgp.remove').click();
        await settle();
        expect(focused()).toBe('account.pgp.remove_confirm');
        button('account.pgp.cancel').click();
        await settle();
        expect(focused()).toBe('account.pgp.remove');

        button('account.pgp.remove').click();
        await settle();
        button('account.pgp.remove_confirm').click();
        await settle();
        await inertia.router.delete.mock.calls[0][1].onSuccess();

        expect(document.activeElement).toBe(field());
    });

    it('removes the key only after the second click, which can be taken back', async () => {
        await render({ fingerprint: FINGERPRINT });

        button('account.pgp.remove').click();
        flushSync();
        button('account.pgp.cancel').click();
        flushSync();
        expect(inertia.router.delete).not.toHaveBeenCalled();

        button('account.pgp.remove').click();
        flushSync();
        button('account.pgp.remove_confirm').click();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'pgp_key',
            'confirmation.action.pgp_key_remove',
        );
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/account/pgp-key',
            expect.anything(),
        );
        inertia.router.delete.mock.calls[0][1].onFinish();
        flushSync();
        expect(button('account.pgp.remove').disabled).toBe(false);
    });

    it('says a save refused for want of a confirmation at the button, in sight', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        await render({ fingerprint: null });
        type(KEY);
        field().form!.requestSubmit();
        await settle();
        const options = inertia.router.put.mock.calls[0][2];
        options.onError({ confirmation: 'confirm again' });
        await options.onFinish();
        await settle();

        const alert = field().form!.querySelector('[role="alert"]')!;
        expect(alert.textContent?.trim()).toBe('confirm again');
        expect(scrolled.mock.contexts).toContain(alert);
        expect(field().value).toBe(KEY);
    });

    it('says a removal refused for want of a confirmation at its button, in sight', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        await render({ fingerprint: FINGERPRINT });
        button('account.pgp.remove').click();
        await settle();
        button('account.pgp.remove_confirm').click();
        await settle();
        const options = inertia.router.delete.mock.calls[0][1];
        options.onError({ confirmation: 'confirm again' });
        await options.onFinish();
        await settle();

        const alert = document.querySelector('[role="alert"]')!;
        expect(alert.textContent?.trim()).toBe('confirm again');
        expect(scrolled.mock.contexts).toContain(alert);
        expect(document.activeElement).toBe(button('account.pgp.remove'));
    });

    it.each(['a save', 'a removal asked for'])(
        'takes an old refusal away once %s begins',
        async (next) => {
            await render({ fingerprint: FINGERPRINT });
            button('account.pgp.remove').click();
            await settle();
            button('account.pgp.remove_confirm').click();
            await settle();
            const refused = inertia.router.delete.mock.calls[0][1];
            refused.onError({ confirmation: 'confirm again' });
            await refused.onFinish();
            await settle();
            expect(document.querySelector('[role="alert"]')).not.toBeNull();

            if (next === 'a save') {
                type(KEY);
                field().form!.requestSubmit();
            } else {
                button('account.pgp.remove').click();
            }
            await settle();

            expect(document.querySelector('[role="alert"]')).toBeNull();
        },
    );

    it('takes the refusal of held mail away once a key is saved', async () => {
        const { default: MailHeldNotice } =
            await import('./MailHeldNotice.svelte');
        await render({ fingerprint: null });
        const held = mount(MailHeldNotice, {
            target: document.body,
            props: { hold: { releasable: true } },
        });
        flushSync();
        button('account.pgp.hold.release').click();
        await settle();
        button('account.pgp.hold.release_confirm').click();
        await settle();
        const refused = inertia.router.delete.mock.calls[0][1];
        refused.onError({ confirmation: 'confirm again' });
        await refused.onFinish();
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();

        type(KEY);
        field().form!.requestSubmit();
        await settle();

        expect(document.querySelector('[role="alert"]')).toBeNull();
        await unmount(held);
    });

    it('does not bring a refusal back when the page is visited again', async () => {
        await render({ fingerprint: null });
        type(KEY);
        field().form!.requestSubmit();
        await settle();
        const refused = inertia.router.put.mock.calls[0][2];
        refused.onError({ confirmation: 'confirm again' });
        await refused.onFinish();
        await settle();

        await unmount(app!);
        await render({ fingerprint: null });

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('shows what the server says about the key, at the field', async () => {
        await render(
            { fingerprint: null },
            { pgp_public_key: 'Not a key for this address.' },
        );

        expect(document.querySelector('#pgp-error')?.textContent).toBe(
            'Not a key for this address.',
        );
        expect(field().getAttribute('aria-invalid')).toBe('true');
        expect(field().getAttribute('aria-describedby')).toContain('pgp-error');
    });
});
