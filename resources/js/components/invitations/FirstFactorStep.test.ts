// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const taken = 'That username was just taken by someone else.';
const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { post: vi.fn(), visit: vi.fn() },
}));
const passkeys = vi.hoisted(() => ({
    register: vi.fn(async (): Promise<unknown> => ({})),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    Passkeys: passkeys,
}));

const { ServerError } = await import('@laravel/passkeys');
const { default: FirstFactorStep } = await import('./FirstFactorStep.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(extra: Record<string, unknown> = {}): Promise<void> {
    inertia.page.props = {
        translations: { 'invitations.redeem.username_taken': taken },
        errors: {},
        passkeys: { rp_id: 'tesserarr.example.org' },
    };
    app = mount(FirstFactorStep as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            invitation: 7,
            methods: ['passkey', 'password'],
            needsUsername: true,
            ...extra,
        },
    });
    flushSync();
    await tick();
}

async function submitWithName(): Promise<void> {
    const input = document.querySelector<HTMLInputElement>(
        'input[autocomplete="username"], input[type="text"]',
    )!;
    input.value = 'kim';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
    document
        .querySelector<HTMLButtonElement>('button[type="submit"]')!
        .form!.requestSubmit();
    await tick();
    await tick();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    passkeys.register.mockReset();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.unstubAllGlobals();
});

describe('first factor step, passkey path', () => {
    /** What the options address answers when it is asked again. */
    const again = (answer: () => Response) =>
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => answer()),
        );
    const refusal = (errors: Record<string, string[]>) => () =>
        new Response(JSON.stringify({ errors }), { status: 422 });
    const field = () =>
        document.querySelector<HTMLInputElement>(
            'input[autocomplete="username"]',
        )!;
    const alertText = () =>
        document.querySelector('p.tr-error[role="alert"]')?.textContent;

    it.each([
        ['just taken (#208)', taken],
        ['refused by a rule of the field', 'The value of "Username" is taken.'],
    ])(
        'shows a username %s at its field, which gets the focus',
        async (_, words) => {
            passkeys.register.mockRejectedValue(new ServerError(words, 422));
            again(refusal({ username: [words] }));
            await render();
            await submitWithName();
            await vi.waitFor(() =>
                expect(document.activeElement).toBe(field()),
            );

            expect(
                document.querySelector('p.tr-field-error')?.textContent,
            ).toBe(words);
            expect(alertText()).toBeUndefined();
        },
    );

    it.each([
        ['another input is refused', refusal({ token: ['Switched off.'] })],
        ['the server does not refuse again', () => new Response('{}')],
        [
            'it does not answer',
            () => {
                throw new TypeError('offline');
            },
        ],
    ])('keeps the refusal in the general alert where %s', async (_, answer) => {
        passkeys.register.mockRejectedValue(
            new ServerError('Switched off.', 422),
        );
        again(answer);
        await render();
        await submitWithName();

        await vi.waitFor(() => expect(alertText()).toContain('Switched off.'));
        expect(document.querySelector('p.tr-field-error')).toBeNull();
    });

    it('keeps any other server error in the general alert', async () => {
        passkeys.register.mockRejectedValue(
            new ServerError('Something else failed.', 500),
        );
        await render();
        await submitWithName();

        expect(
            document.querySelector('p.tr-error[role="alert"]')?.textContent,
        ).toContain('Something else failed.');
    });
});

describe('first factor step, recovery of an account that has a factor', () => {
    const choosePassword = (): void => {
        document
            .querySelectorAll<HTMLButtonElement>('[role="radio"]')[1]!
            .click();
        flushSync();
        for (const field of document.querySelectorAll<HTMLInputElement>(
            'input[type="password"]',
        )) {
            field.value = 'another-horse-battery';
            field.dispatchEvent(new Event('input', { bubbles: true }));
        }
        flushSync();
    };
    const submit = (): HTMLButtonElement =>
        document.querySelector<HTMLButtonElement>('button[type="submit"]')!;

    it('offers the passkey first, and a password only after the box is ticked', async () => {
        inertia.router.post.mockReset();
        await render({ needsUsername: false, secondFactor: true });
        expect(
            document
                .querySelectorAll('[role="radio"]')[0]!
                .getAttribute('aria-checked'),
        ).toBe('true');
        choosePassword();
        expect(submit().disabled).toBe(true);

        document
            .querySelector<HTMLInputElement>('input[type="checkbox"]')!
            .click();
        flushSync();
        expect(submit().disabled).toBe(false);
        submit().form!.requestSubmit();
        await tick();

        expect(inertia.router.post.mock.calls[0]![1]).toMatchObject({
            second_factor_acknowledged: true,
        });
    });

    it('offers to restore access, not to create an account', async () => {
        await render({ needsUsername: false });
        choosePassword();

        expect(submit().textContent?.trim()).toBe('invitations.redeem.restore');
    });

    it('asks for no tick when the account has no factor', async () => {
        await render({ needsUsername: false });
        choosePassword();

        expect(document.querySelector('input[type="checkbox"]')).toBeNull();
        expect(submit().disabled).toBe(false);
    });
});
