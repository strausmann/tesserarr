// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The reset of another account's second factor with its real request code (lib/mfa.ts), when no answer comes.
const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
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

const { default: SecondFactors } = await import('./SecondFactors.svelte');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    flushSync();
    await tick();
};

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.page.props = { translations: {} };
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.unstubAllGlobals();
});

describe('resetting a second factor without an answer', () => {
    it.each([
        [
            'the network fails',
            async () => {
                throw new TypeError('offline');
            },
        ],
        [
            'the server answers 500',
            async () =>
                new Response('{"message":"Server Error"}', { status: 500 }),
        ],
    ])('says so and stays usable when %s', async (_, answer) => {
        vi.stubGlobal('fetch', vi.fn(answer));
        app = mount(SecondFactors as Component<Record<string, unknown>>, {
            target: document.body,
            props: {
                userId: 7,
                name: 'Sam',
                canReset: true,
                mfa: {
                    required: false,
                    everybody: false,
                    totp_at: '2026-11-12T10:00:00Z',
                    passkeys: [],
                    recovery: { remaining: 9, exists: true, total: 10 },
                },
            },
        });
        flushSync();
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.trim() === 'users.mfa.reset')!
            .click();
        flushSync();

        document
            .querySelector<HTMLFormElement>('[role="dialog"] form')!
            .requestSubmit();
        await settle();

        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'users.mfa.reset_error.failed',
        );
        expect(
            document.querySelector<HTMLButtonElement>(
                '[role="dialog"] button[type="submit"]',
            )!.disabled,
        ).toBe(false);
    });
});
