// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ProofKind } from '@/lib/confirmation';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
}));
const passkeys = vi.hoisted(() => ({
    verify: vi.fn(async (): Promise<unknown> => ({})),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    Passkeys: passkeys,
}));

const { default: ConfirmDialog } = await import('./ConfirmDialog.svelte');
const { ensureConfirmed, settleConfirmation } =
    await import('@/lib/confirmation.svelte');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((r) => setTimeout(r, 0));
        await tick();
    }
    flushSync();
};

/** Opens the dialog for a change with these ways; the promise resolves with what the person did. */
async function open(kinds: ProofKind[]): Promise<{ result: () => unknown }> {
    let result: unknown = 'open';
    void ensureConfirmed('add_passkey', 'Add a passkey', async () => ({
        confirmed: false,
        kinds,
    })).then((value) => (result = value));
    await settle();

    return { result: () => result };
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

const shown = (text: string) =>
    [...document.querySelectorAll('button')].some(
        (b) => b.textContent?.trim() === text,
    );

// At the field where there is one, else a line of its own.
const alert = () =>
    document.querySelector('.tr-field-error, .tr-error[role="alert"]');

function type(value: string): void {
    const input = document.querySelector<HTMLInputElement>(
        '[role="dialog"] input',
    )!;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

async function submit(): Promise<void> {
    document.querySelector('form')!.requestSubmit();
    await settle();
}

beforeEach(() => {
    document.body.innerHTML = '';
    // No translations: every text shows its key.
    inertia.page.props = {
        translations: {},
        passkeys: { rp_id: 'tesserarr.example.org' },
    };
    passkeys.verify.mockReset();
    passkeys.verify.mockResolvedValue({});
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    app = mount(ConfirmDialog as Component<Record<string, unknown>>, {
        target: document.body,
    });
    flushSync();
});

afterEach(() => {
    settleConfirmation(false);
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.unstubAllGlobals();
});

describe('the confirmation dialog', () => {
    it('confirms with a passkey as the first way and closes', async () => {
        const opened = await open(['passkey', 'totp']);
        expect(document.querySelector('[role="dialog"]')).not.toBeNull();
        expect(document.body.textContent).toContain('Add a passkey');

        button('confirmation.with_passkey').click();
        await settle();

        expect(passkeys.verify).toHaveBeenCalledOnce();
        expect(opened.result()).toBe(true);
        expect(document.querySelector('[role="dialog"]')).toBeNull();
    });

    it('stays open and says why when the passkey prompt is cancelled', async () => {
        passkeys.verify.mockRejectedValue(
            new DOMException('closed', 'NotAllowedError'),
        );
        const opened = await open(['passkey']);

        button('confirmation.with_passkey').click();
        await settle();

        expect(alert()?.textContent).toBe('passkeys.cancelled');
        expect(opened.result()).toBe('open');
        expect(button('confirmation.with_passkey').disabled).toBe(false);
        expect(shown('confirmation.use_code')).toBe(false);
    });

    it('takes a code once it has six digits, and shows why a wrong one is refused', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({ errors: { code: ['Wrong code.'] } }),
                    { status: 422 },
                ),
            )
            .mockResolvedValue(new Response('{}', { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);
        const opened = await open(['passkey', 'totp']);
        button('confirmation.use_code').click();
        await settle();

        type('123');
        expect(button('confirmation.confirm').disabled).toBe(true);
        type('000000');
        expect(button('confirmation.confirm').disabled).toBe(false);
        await submit();
        expect(alert()?.textContent).toBe('Wrong code.');
        expect(opened.result()).toBe('open');

        type('123456');
        await submit();
        expect(fetchMock.mock.calls[1][0]).toBe(
            '/confirmation/add_passkey/totp',
        );
        expect(opened.result()).toBe(true);
    });

    it('goes back from the code to the passkey and forgets the refusal', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status: 422 })),
        );
        await open(['totp', 'passkey']);
        type('000000');
        await submit();
        expect(alert()?.textContent).toBe('confirmation.failed');

        button('confirmation.use_passkey').click();
        await settle();

        expect(alert()).toBeNull();
        expect(shown('confirmation.with_passkey')).toBe(true);
    });

    it('offers the password only to set up the first second factor', async () => {
        const fetchMock = vi.fn(
            async () => new Response('{}', { status: 200 }),
        );
        vi.stubGlobal('fetch', fetchMock);
        const opened = await open(['password_bootstrap']);
        expect(document.body.textContent).toContain(
            'confirmation.password_only_first',
        );
        expect(button('confirmation.with_password').disabled).toBe(true);

        type('a long secret');
        await submit();

        expect((fetchMock.mock.calls[0] as unknown[])[0]).toBe(
            '/confirmation/add_passkey/password',
        );
        expect(opened.result()).toBe(true);
    });

    it('confirms with the fresh sign-in of an account without a password, or says why not', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ message: 'Sign in again.' }), {
                    status: 403,
                }),
            )
            .mockResolvedValue(new Response('{}', { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);
        const opened = await open(['upstream_bootstrap']);

        button('confirmation.with_upstream').click();
        await settle();
        expect(alert()?.textContent).toBe('Sign in again.');

        button('confirmation.with_upstream').click();
        await settle();
        expect(opened.result()).toBe(true);
    });

    it('says so when the account has no way to confirm', async () => {
        await open([]);

        expect(document.body.textContent).toContain('confirmation.none');
        expect(shown('confirmation.with_passkey')).toBe(false);
    });

    it('resolves as cancelled with the button and with the close button', async () => {
        const first = await open(['passkey']);
        button('confirmation.cancel').click();
        await settle();
        expect(first.result()).toBe(false);
        expect(document.querySelector('[role="dialog"]')).toBeNull();

        const second = await open(['passkey']);
        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();
        expect(second.result()).toBe(false);
    });

    it.each([
        ['totp', '123456'],
        ['password_bootstrap', 'a long secret'],
    ] as const)(
        'stays usable and says so when the network fails (%s)',
        async (kind, secret) => {
            vi.stubGlobal(
                'fetch',
                vi.fn(async () => {
                    throw new TypeError('offline');
                }),
            );
            const opened = await open([kind]);
            type(secret);
            await submit();

            expect(alert()?.textContent).toBe('confirmation.failed');
            expect(
                document.querySelector<HTMLButtonElement>(
                    'button[type="submit"]',
                )!.disabled,
            ).toBe(false);
            expect(opened.result()).toBe('open');
        },
    );

    it('stays usable and says so when the network fails on the fresh sign-in', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new TypeError('offline');
            }),
        );
        await open(['upstream_bootstrap']);

        button('confirmation.with_upstream').click();
        await settle();

        expect(alert()?.textContent).toBe('confirmation.failed');
        expect(button('confirmation.with_upstream').disabled).toBe(false);
    });
});

describe('a refused proof', () => {
    const field = () =>
        document.querySelector<HTMLInputElement>('[role="dialog"] input')!;

    // Without this the dialog is silent and the focus stays on the button (components with a JSON answer).
    it('takes the focus to the field the server refused', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({ errors: { code: ['Wrong code.'] } }),
                        { status: 422 },
                    ),
            ),
        );
        await open(['totp']);
        type('000000');
        button('confirmation.confirm').focus();
        await submit();

        expect(field().getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(field());
    });

    it.each([
        ['no answer', null],
        ['the rate limit', 429],
        ['a fault of the server', 500],
    ])(
        'says %s without calling the code wrong, and keeps it',
        async (_, status) => {
            vi.stubGlobal(
                'fetch',
                vi.fn(async () => {
                    if (status === null) {
                        throw new TypeError('offline');
                    }

                    return new Response('{}', { status });
                }),
            );
            await open(['totp']);
            type('000000');
            await submit();

            expect(field().getAttribute('aria-invalid')).not.toBe('true');
            expect(field().value).toBe('000000');
            expect(
                document.querySelector(
                    '[role="dialog"] .tr-error[role="alert"]',
                )?.textContent,
            ).not.toBe('');
        },
    );
});

describe('an answer that comes after "Cancel"', () => {
    /** Asks for a second, different change and tells what became of it. */
    async function openOther(): Promise<{ result: () => unknown }> {
        let result: unknown = 'open';
        void ensureConfirmed('remove_totp', 'Remove the app', async () => ({
            confirmed: false,
            kinds: ['totp'],
        })).then((value) => (result = value));
        await settle();

        return { result: () => result };
    }

    it.each([
        ['accepted', 200],
        ['refused', 422],
    ])(
        'does not touch the next confirmation when the proof by code was %s',
        async (_, status) => {
            let answer: (response: Response) => void = () => {};
            vi.stubGlobal(
                'fetch',
                vi.fn(
                    () =>
                        new Promise<Response>((resolve) => (answer = resolve)),
                ),
            );
            const first = await open(['totp']);
            type('123456');
            await submit();
            button('confirmation.cancel').click();
            await settle();
            const second = await openOther();

            answer(
                new Response(
                    JSON.stringify({ errors: { code: ['Old refusal.'] } }),
                    { status },
                ),
            );
            await settle();

            expect(first.result()).toBe(false);
            expect(second.result()).toBe('open');
            expect(alert()).toBeNull();
            expect(document.body.textContent).toContain('Remove the app');
            type('654321');
            expect(button('confirmation.confirm').disabled).toBe(false);
        },
    );

    it('does not confirm the next change with a late passkey', async () => {
        let approve: (value: unknown) => void = () => {};
        passkeys.verify.mockImplementationOnce(
            () => new Promise((resolve) => (approve = resolve)),
        );
        await open(['passkey']);
        button('confirmation.with_passkey').click();
        await settle();
        button('confirmation.cancel').click();
        await settle();
        const second = await openOther();

        approve({});
        await settle();

        expect(second.result()).toBe('open');
        expect(document.body.textContent).toContain('Remove the app');
    });
});

describe('a refusal that is no field’s', () => {
    /** How many live regions hold the words: one announcement each. */
    const regions = (words: string) =>
        [
            ...document.querySelectorAll(
                '[role="alert"], [role="status"], [aria-live]',
            ),
        ].filter((region) => region.textContent?.includes(words)).length;

    it.each([
        ['no answer', null, 'confirmation.failed'],
        ['an expired page', 419, 'request.expired'],
        ['the rate limit', 429, 'request.throttled'],
        ['a fault of the server', 500, 'request.failed'],
    ])('is said once, in our words, for %s', async (_, status, words) => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                if (status === null) {
                    throw new TypeError('offline');
                }

                return new Response(
                    JSON.stringify({ message: 'CSRF token mismatch.' }),
                    { status },
                );
            }),
        );
        await open(['totp']);
        type('000000');
        await submit();

        const line = document.querySelector(
            '[role="dialog"] .tr-error[role="alert"]',
        )!.textContent!;
        expect(line).toContain(words);
        expect(regions(line)).toBe(1);
    });
});
