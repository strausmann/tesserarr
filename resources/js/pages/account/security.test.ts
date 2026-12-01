// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { patch: vi.fn(), delete: vi.fn(), reload: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));
const passkeys = vi.hoisted(() => ({ register: vi.fn(async () => ({})) }));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    Passkeys: passkeys,
}));

const { default: Security } = await import('./Security.svelte');

let app: ReturnType<typeof mount> | undefined;

const laptop = {
    id: 3,
    name: 'Laptop',
    created_at: '2026-11-20T10:00:00Z',
    last_used_at: '2026-11-30T10:00:00Z',
};

async function render(list: unknown[] = [laptop]): Promise<void> {
    // No translations: every label shows its key, which the tests look for.
    inertia.page.props = {
        translations: {},
        errors: {},
        passkeys: { rp_id: 'tesserarr.example.org' },
    };
    app = mount(Security as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            security: {
                passkeys: list.length,
                two_factor: false,
                passkey_list: list,
            },
        },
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
    ].find(
        (b) =>
            b.textContent?.trim() === text ||
            b.getAttribute('aria-label') === text,
    );
    if (!found) {
        throw new Error(`no button ${text}`);
    }

    return found;
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    for (const fn of [
        ...Object.values(inertia.router),
        confirmation.ensureConfirmed,
        passkeys.register,
    ]) {
        fn.mockClear();
    }
    confirmation.ensureConfirmed.mockImplementation(async () => true);
    passkeys.register.mockImplementation(async () => ({}));
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Passkeys in My account', () => {
    it('says so when the account has no passkey', async () => {
        await render([]);
        expect(document.body.textContent).toContain('account.passkeys.empty');
    });

    it('lists each passkey with when it was added and last used', async () => {
        await render();
        expect(document.body.textContent).toContain('Laptop');
        expect(document.body.textContent).toContain('account.passkeys.used');
    });

    it('adds a passkey after the confirmation and reloads the list', async () => {
        await render();
        button('account.passkeys.add').click();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'add_passkey',
            expect.any(String),
        );
        expect(passkeys.register).toHaveBeenCalledOnce();
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['security'],
        });
    });

    it('adds nothing when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockImplementation(async () => false);
        await render();
        button('account.passkeys.add').click();
        await settle();

        expect(passkeys.register).not.toHaveBeenCalled();
    });

    it('explains a passkey that the browser refused', async () => {
        passkeys.register.mockImplementation(async () => {
            throw new DOMException('cancelled', 'NotAllowedError');
        });
        await render();
        button('account.passkeys.add').click();
        await settle();

        expect(document.querySelector('[role="alert"]')).not.toBeNull();
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('renames a passkey after the confirmation, with the trimmed name', async () => {
        await render();
        button('account.passkeys.edit').click();
        await settle();
        const input = document.querySelector<HTMLInputElement>(
            'dialog input, [role="dialog"] input',
        )!;
        input.value = '  Work laptop ';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        input.form!.requestSubmit();
        await settle();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'rename_passkey',
            expect.any(String),
        );
        expect(inertia.router.patch).toHaveBeenCalledWith(
            '/user/passkeys/3',
            { name: 'Work laptop' },
            expect.anything(),
        );
    });

    it('removes a passkey after the confirmation, and not without it', async () => {
        await render();
        button('account.passkeys.edit').click();
        await settle();

        confirmation.ensureConfirmed.mockImplementation(async () => false);
        button('account.passkeys.remove').click();
        await settle();
        expect(inertia.router.delete).not.toHaveBeenCalled();

        confirmation.ensureConfirmed.mockImplementation(async () => true);
        button('account.passkeys.remove').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenLastCalledWith(
            'remove_passkey',
            expect.any(String),
        );
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/user/passkeys/3',
            expect.anything(),
        );
    });
});
