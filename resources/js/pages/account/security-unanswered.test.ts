// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The authenticator app in "My account" with its real request code (lib/mfa.ts), when no answer comes.
const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { reload: vi.fn(), visit: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => ({
    ensureConfirmed: async () => true,
}));

const { default: Security } = await import('./Security.svelte');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((r) => setTimeout(r, 0));
        await tick();
    }
    flushSync();
};

function render(twoFactor: boolean): void {
    app = mount(Security as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            security: {
                passkeys: 0,
                two_factor: twoFactor,
                passkey_list: [],
            },
        },
    });
    flushSync();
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

const offline = async (): Promise<Response> => {
    throw new TypeError('offline');
};
const alerts = () =>
    [...document.querySelectorAll('[role="alert"]')].map((a) => a.textContent);

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.page.props = { translations: {}, errors: {} };
    inertia.router.reload.mockReset();
    inertia.router.visit.mockReset();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.unstubAllGlobals();
});

describe('the authenticator app without an answer', () => {
    it('says that it could not be removed', async () => {
        vi.stubGlobal('fetch', vi.fn(offline));
        render(true);

        button('account.totp.remove').click();
        await settle();

        expect(alerts()).toContain('request.failed');
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('leaves "loading" and says so when the set-up cannot be started', async () => {
        vi.stubGlobal('fetch', vi.fn(offline));
        render(false);

        button('account.totp.setup').click();
        await settle();

        expect(alerts()).toContain('request.failed');
        expect(document.body.textContent).not.toContain('account.totp.loading');
    });

    it('keeps the confirm button usable when the first code gets no answer', async () => {
        let gone = false;
        vi.stubGlobal(
            'fetch',
            vi.fn(async (input: string) => {
                if (gone) {
                    return offline();
                }

                return new Response(
                    String(input).includes('qr-code')
                        ? '{"svg":"<svg/>"}'
                        : '{"secretKey":"ABCDEFGH"}',
                );
            }),
        );
        render(false);
        button('account.totp.setup').click();
        await settle();
        gone = true;
        const input = document.querySelector<HTMLInputElement>(
            '[role="dialog"] input[autocomplete="one-time-code"]',
        )!;
        const type = (value: string) => {
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            flushSync();
        };

        type('123456');
        input.form!.requestSubmit();
        await settle();

        // Said on its own: the code was never judged, so its field is not marked and keeps it.
        expect(input.getAttribute('aria-invalid')).not.toBe('true');
        expect(input.value).toBe('123456');
        expect(alerts()).toContain('request.failed');
        type('654321');
        expect(button('account.totp.confirm').disabled).toBe(false);
        expect(inertia.router.visit).not.toHaveBeenCalled();
    });
});
