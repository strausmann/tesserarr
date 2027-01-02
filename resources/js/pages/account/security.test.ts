// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: {
        patch: vi.fn(),
        delete: vi.fn(),
        reload: vi.fn(),
        post: vi.fn(),
        visit: vi.fn(),
    },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));
const passkeys = vi.hoisted(() => ({ register: vi.fn(async () => ({})) }));
const mfa = vi.hoisted(() => ({
    removeTotp: vi.fn(
        async (): Promise<{
            ok: boolean;
            field?: string;
            message?: string;
        }> => ({ ok: true }),
    ),
    startTotp: vi.fn(async () => ({ ok: true })),
    totpSetup: vi.fn(async (): Promise<{ qr: string; key: string } | null> => ({
        qr: '<svg/>',
        key: 'ABCDEFGH',
    })),
    confirmTotp: vi.fn(
        async (): Promise<{
            ok: boolean;
            field?: string;
            message?: string;
        }> => ({ ok: true }),
    ),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@/lib/mfa', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    ...mfa,
}));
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

async function render(
    list: unknown[] = [laptop],
    extra: Record<string, unknown> = {},
): Promise<void> {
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
                ...extra,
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
        ...Object.values(mfa),
    ]) {
        fn.mockClear();
    }
    confirmation.ensureConfirmed.mockImplementation(async () => true);
    passkeys.register.mockImplementation(async () => ({}));
    mfa.removeTotp.mockImplementation(async () => ({ ok: true }));
    mfa.startTotp.mockImplementation(async () => ({ ok: true }));
    mfa.totpSetup.mockImplementation(async () => ({
        qr: '<svg/>',
        key: 'ABCDEFGH',
    }));
    mfa.confirmTotp.mockImplementation(async () => ({ ok: true }));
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
        expect(document.body.textContent?.replace(/\s+/g, ' ')).toContain(
            'account.passkeys.added · account.passkeys.used',
        );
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
            only: ['security', 'ways'],
        });
    });

    it('shows the recovery codes after the first passkey of an account without a second factor', async () => {
        await render([], { two_factor: false });
        button('account.passkeys.add').click();
        await settle();

        expect(passkeys.register).toHaveBeenCalledOnce();
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/account/recovery-codes',
        );
        expect(inertia.router.reload).not.toHaveBeenCalled();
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

    it('puts a refusal at the button that asked, above the list, and brings it into view', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        passkeys.register.mockImplementation(async () => {
            throw new DOMException('cancelled', 'NotAllowedError');
        });
        await render();
        button('account.passkeys.add').click();
        await settle();

        const alert = document.querySelector('[role="alert"]')!;
        const list = document.querySelector('ul')!;
        expect(
            alert.compareDocumentPosition(list) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(scrolled).toHaveBeenCalledWith({ block: 'nearest' });
        expect(scrolled.mock.contexts[0]).toBe(alert);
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

    it.each([
        ['removal', 'login_method'],
        ['new name', 'name'],
    ])(
        'says in the dialog why the server refused the %s',
        async (what, key) => {
            await render();
            button('account.passkeys.edit').click();
            await settle();
            if (what === 'removal') {
                button('account.passkeys.remove').click();
            } else {
                document
                    .querySelector<HTMLInputElement>(
                        'dialog input, [role="dialog"] input',
                    )!
                    .form!.requestSubmit();
            }
            await settle();
            const options = (
                what === 'removal'
                    ? inertia.router.delete.mock.calls.at(-1)![1]
                    : inertia.router.patch.mock.calls.at(-1)![2]
            ) as { onError: (errors: Record<string, string>) => void };
            const scrolled = vi.fn();
            Element.prototype.scrollIntoView = scrolled;
            options.onError({ [key]: 'said by the server' });
            flushSync();

            const alert = document.querySelector(
                'dialog [role="alert"], [role="dialog"] [role="alert"]',
            );
            expect(alert?.textContent?.trim()).toBe('said by the server');
            expect(scrolled.mock.contexts).toContain(alert);
        },
    );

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

describe('The authenticator app and the recovery codes in My account', () => {
    const withApp = {
        two_factor: true,
        two_factor_at: '2026-11-12T10:00:00Z',
        recovery: { remaining: 7, exists: true, total: 10 },
        mfa: { required: true, everybody: false },
    };

    it('says whether the account needs a second factor and what fulfils it', async () => {
        await render([laptop], withApp);
        const note = document.querySelector(
            '[data-testid="mfa-note"]',
        )!.textContent!;
        expect(note).toContain('account.mfa.administrative');
        expect(note).toContain('account.mfa.by_both');
    });

    it('shows no note for an account that needs no second factor', async () => {
        await render([], { mfa: { required: false, everybody: false } });
        expect(document.querySelector('[data-testid="mfa-note"]')).toBeNull();
    });

    it('names what fulfils it for each mix of factors', async () => {
        await render([], {
            two_factor: true,
            mfa: { required: true, everybody: true },
        });
        expect(document.body.textContent).toContain('account.mfa.everybody');
        expect(document.body.textContent).toContain('account.mfa.by_totp');
        void unmount(app!);
        await render([laptop], { mfa: { required: true, everybody: false } });
        expect(document.body.textContent).toContain('account.mfa.by_passkey');
        void unmount(app!);
        await render([], { mfa: { required: true, everybody: false } });
        expect(document.body.textContent).toContain('account.mfa.by_none');
    });

    it('offers to set the app up when there is none, after the confirmation', async () => {
        await render([]);
        expect(document.body.textContent).toContain('account.totp.none');
        button('account.totp.setup').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'setup_totp',
            expect.any(String),
        );
        expect(mfa.startTotp).toHaveBeenCalledWith(false);
        expect(document.body.textContent).toContain('ABCDEFGH');
    });

    it('sets the app up anew, and goes to the codes once its first code is confirmed', async () => {
        await render([laptop], withApp);
        button('account.totp.replace').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'setup_totp',
            expect.any(String),
        );
        expect(mfa.startTotp).toHaveBeenCalledWith(true);

        const input = document.querySelector<HTMLInputElement>(
            '[role="dialog"] input[autocomplete="one-time-code"]',
        )!;
        input.value = '123456';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        input.form!.requestSubmit();
        await settle();
        expect(mfa.confirmTotp).toHaveBeenCalledWith('123456');
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/account/recovery-codes',
        );
    });

    it('starts nothing when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockImplementation(async () => false);
        await render([laptop], withApp);
        button('account.totp.replace').click();
        button('account.totp.remove').click();
        button('account.codes.new').click();
        await settle();
        expect(mfa.startTotp).not.toHaveBeenCalled();
        expect(mfa.removeTotp).not.toHaveBeenCalled();
        expect(inertia.router.post).not.toHaveBeenCalled();
    });

    it('removes the app after the confirmation, and shows why when it is refused', async () => {
        await render([laptop], withApp);
        button('account.totp.remove').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'remove_totp',
            expect.any(String),
        );
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['security', 'ways'],
        });

        mfa.removeTotp.mockImplementation(async () => ({
            ok: false,
            field: 'second_factor',
            message: 'Set up another first.',
        }));
        button('account.totp.remove').click();
        await settle();
        expect(document.querySelector('[role="alert"]')!.textContent).toContain(
            'Set up another first.',
        );
    });

    it('shows the codes left and makes new ones after the confirmation', async () => {
        await render([laptop], withApp);
        expect(document.body.textContent).toContain('account.codes.left');
        button('account.codes.new').click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'regenerate_recovery_codes',
            expect.any(String),
        );
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/account/recovery-codes',
            {},
            expect.anything(),
        );
    });

    it('takes the refusal of a removal away once a new name is sent', async () => {
        await render();
        button('account.passkeys.edit').click();
        await settle();
        button('account.passkeys.remove').click();
        await settle();
        const options = inertia.router.delete.mock.calls[0]![1] as {
            onError: (errors: Record<string, string>) => void;
        };
        options.onError({ login_method: 'the last way' });
        await settle();
        expect(document.querySelector('[role="alert"]')).not.toBeNull();

        document
            .querySelector<HTMLInputElement>('[role="dialog"] input')!
            .form!.requestSubmit();
        await settle();

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('says why new codes were refused for want of a confirmation', async () => {
        await render([laptop], withApp);
        button('account.codes.new').click();
        await settle();
        const options = inertia.router.post.mock.calls[0]![2] as {
            onError: (errors: Record<string, string>) => void;
        };
        options.onError({ confirmation: 'confirm again' });
        await settle();

        expect(
            document.querySelector('[role="alert"]')?.textContent?.trim(),
        ).toBe('confirm again');
    });

    it('offers no codes to an account without a second factor', async () => {
        await render([], {
            recovery: { remaining: 0, exists: false, total: 10 },
        });
        expect(document.body.textContent).toContain('account.codes.none');
        expect(document.body.textContent).toContain(
            'account.codes.need_factor',
        );
        expect(button('account.codes.new').disabled).toBe(true);
    });

    it('says so when the set-up cannot start', async () => {
        mfa.totpSetup.mockImplementation(async () => null);
        await render([]);
        button('account.totp.setup').click();
        await settle();
        expect(document.body.textContent).toContain(
            'account.totp.setup_failed',
        );
    });

    it('keeps the dialog open with a message for a wrong code', async () => {
        mfa.confirmTotp.mockImplementation(async () => ({
            ok: false,
            field: 'code',
            message: '',
        }));
        await render([]);
        button('account.totp.setup').click();
        await settle();
        const input = document.querySelector<HTMLInputElement>(
            '[role="dialog"] input[autocomplete="one-time-code"]',
        )!;
        input.value = '000000';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        input.form!.requestSubmit();
        await settle();
        expect(document.body.textContent).toContain('account.totp.code_failed');
        expect(inertia.router.visit).not.toHaveBeenCalled();
    });
});
