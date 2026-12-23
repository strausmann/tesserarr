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

async function render(): Promise<void> {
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
});

describe('first factor step, passkey path', () => {
    it('shows a taken username on the field, not in the general alert (#208)', async () => {
        passkeys.register.mockRejectedValue(new ServerError(taken, 422));
        await render();
        await submitWithName();

        expect(document.querySelector('p.tr-field-error')?.textContent).toBe(
            taken,
        );
        expect(document.querySelector('p.tr-error[role="alert"]')).toBeNull();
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
