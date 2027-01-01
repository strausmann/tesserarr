// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));
const mfa = vi.hoisted(() => ({
    resetFactor: vi.fn(
        async (): Promise<
            | { ok: true; url: string; mail: string }
            | { ok: false; reason: string }
        > => ({
            ok: true,
            url: 'https://example.org/invite#token',
            mail: 'none',
        }),
    ),
}));
// A fresh confirmation is given at once here; the dialog has its own tests.
vi.mock('@/lib/confirmation.svelte', async (original) => ({
    ...(await original()),
    ensureConfirmed: vi.fn(() => Promise.resolve(true)),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));
vi.mock('@/lib/mfa', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    ...mfa,
}));

const { default: SecondFactors } = await import('./SecondFactors.svelte');
const { reactive } = await import('./second-factors.test-support.svelte');

let app: ReturnType<typeof mount> | undefined;

const base = {
    required: false,
    everybody: false,
    totp_at: '2026-11-12T10:00:00Z',
    passkeys: [{ id: 4, name: 'Phone', created_at: null }],
    recovery: { remaining: 9, exists: true, total: 10 },
};

async function render(props: Record<string, unknown>): Promise<void> {
    inertia.page.props = { translations: {} };
    app = mount(SecondFactors as Component<Record<string, unknown>>, {
        target: document.body,
        props: { userId: 7, name: 'Sam', canReset: true, ...props },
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

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    mfa.resetFactor.mockClear();
    mfa.resetFactor.mockImplementation(async () => ({
        ok: true,
        url: 'https://example.org/invite#token',
        mail: 'none',
    }));
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Second factors on the user detail', () => {
    it('shows what the account has, never a code', async () => {
        await render({ mfa: base });
        const text = document.body.textContent!;
        expect(text).toContain('users.mfa.by_both');
        expect(text).toContain('users.mfa.not_required');
        expect(text).toContain('Phone');
        expect(text).toContain('users.mfa.codes_left');
    });

    it('names each mix of factors and why one is required', async () => {
        await render({ mfa: { ...base, passkeys: [], required: true } });
        expect(document.body.textContent).toContain('users.mfa.by_totp');
        expect(document.body.textContent).toContain('users.mfa.required_role');
        void unmount(app!);
        await render({
            mfa: {
                ...base,
                totp_at: null,
                required: true,
                everybody: true,
                recovery: { remaining: 0, exists: false, total: 10 },
            },
        });
        expect(document.body.textContent).toContain('users.mfa.by_passkey');
        expect(document.body.textContent).toContain(
            'users.mfa.required_everybody',
        );
        expect(document.body.textContent).toContain('users.mfa.no_codes');
    });

    it('removes a passkey together with a recovery invitation and shows the link once', async () => {
        const onreset = vi.fn();
        const copy = vi.fn(async () => {});
        await render({ mfa: base, onreset, copy });
        button('users.mfa.reset').click();
        flushSync();
        document
            .querySelector<HTMLInputElement>('input[value="passkey:4"]')!
            .click();
        document
            .querySelector<HTMLInputElement>(
                '[role="dialog"] input[type="checkbox"]',
            )!
            .click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();
        await settle();

        expect(mfa.resetFactor).toHaveBeenCalledWith(
            7,
            { factor: 'passkey', passkey: 4 },
            true,
        );
        expect(onreset).toHaveBeenCalledOnce();
        expect(document.body.textContent).toContain(
            'https://example.org/invite#token',
        );
        button('invitations.copy').click();
        await settle();
        expect(copy).toHaveBeenCalledWith('https://example.org/invite#token');
        button('invitations.done.close').click();
        flushSync();
    });

    it('resets the app or everything, and says why it was refused', async () => {
        await render({ mfa: base });
        button('users.mfa.reset').click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();
        await settle();
        expect(mfa.resetFactor).toHaveBeenLastCalledWith(
            7,
            { factor: 'totp' },
            false,
        );

        mfa.resetFactor.mockImplementation(async () => ({
            ok: false,
            reason: 'privilege_escalation',
        }));
        button('users.mfa.reset').click();
        flushSync();
        document.querySelector<HTMLInputElement>('input[value="all"]')!.click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();
        await settle();
        expect(mfa.resetFactor).toHaveBeenLastCalledWith(
            7,
            { factor: 'all' },
            false,
        );
        expect(document.querySelector('[role="alert"]')!.textContent).toBe(
            'users.mfa.reset_error.privilege_escalation',
        );
    });

    it('removes nothing without a fresh confirmation and comes back to the question', async () => {
        const confirm = vi.fn(() => Promise.resolve(false));
        mfa.resetFactor.mockClear();
        await render({ mfa: base, openLinks: 1, confirm });
        button('users.mfa.reset').click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();
        await settle();

        expect(confirm).toHaveBeenCalledWith(
            'reset_factors',
            'confirmation.action.reset_factors',
        );
        expect(mfa.resetFactor).not.toHaveBeenCalled();
        expect(document.querySelector('[role="dialog"] form')).not.toBeNull();
        expect(document.body.textContent).toContain('users.links.recovery');
    });

    it('offers no reset without the permissions or without a factor', async () => {
        await render({ mfa: base, canReset: false });
        expect(document.body.textContent).not.toContain('users.mfa.reset');
        void unmount(app!);
        await render({ mfa: { ...base, totp_at: null, passkeys: [] } });
        expect(document.body.textContent).toContain('users.mfa.by_none');
        expect(document.body.textContent).not.toContain('users.mfa.reset_lead');
    });
});

describe('the focus after the recovery link', () => {
    it('goes to the heading when the last factor and its button are gone', async () => {
        const props = reactive({
            userId: 7,
            name: 'Sam',
            canReset: true,
            mfa: { ...base, passkeys: [] as typeof base.passkeys },
            onreset: () => {
                props.mfa = {
                    ...props.mfa,
                    totp_at: null as unknown as string,
                };
            },
        });
        inertia.page.props = { translations: {} };
        app = mount(SecondFactors as Component<Record<string, unknown>>, {
            target: document.body,
            props,
        });
        flushSync();
        button('users.mfa.reset').click();
        flushSync();
        button('users.mfa.reset_confirm').form!.requestSubmit();
        await settle();
        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();

        expect(document.activeElement?.id).toBe('h-mfa');
    });
});
