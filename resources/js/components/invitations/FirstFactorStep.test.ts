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
    /** The passkey client as it refuses: one request, answered with `body`, and the message of the answer thrown. */
    const refuses = (
        status: number,
        message: string,
        errors?: Record<string, string[]>,
    ) => {
        const sent = vi.fn(
            async () =>
                new Response(JSON.stringify({ message, errors }), { status }),
        );
        vi.stubGlobal('fetch', sent);
        passkeys.register.mockImplementation(async () => {
            await fetch('/invite/1/passkey/options');
            throw new ServerError(message, status);
        });

        return sent;
    };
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
        'shows a username %s at its field, with the one request it took',
        async (_, words) => {
            const sent = refuses(422, words, { username: [words] });
            await render();
            await submitWithName();
            await vi.waitFor(() =>
                expect(document.activeElement).toBe(field()),
            );

            expect(
                document.querySelector('p.tr-field-error')?.textContent,
            ).toBe(words);
            expect(alertText()).toBeUndefined();
            expect(sent).toHaveBeenCalledTimes(1);
        },
    );

    it('keeps a refusal of another input in the general alert', async () => {
        refuses(422, 'Switched off.', { token: ['Switched off.'] });
        await render();
        await submitWithName();

        await vi.waitFor(() => expect(alertText()).toContain('Switched off.'));
        expect(document.querySelector('p.tr-field-error')).toBeNull();
    });

    it('says in its own words that the server failed, not in the framework’s', async () => {
        refuses(500, 'Server Error');
        await render();
        await submitWithName();

        await vi.waitFor(() => expect(alertText()).toContain('request.failed'));
        expect(alertText()).not.toContain('Server Error');
    });
});
