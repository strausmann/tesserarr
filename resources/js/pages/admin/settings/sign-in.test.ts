// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { put: vi.fn() },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: SignIn } = await import('./SignIn.svelte');

let app: ReturnType<typeof mount> | undefined;

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.put.mockClear();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Sign-in settings: second factor', () => {
    it('saves the switch for everybody once it changed; the rule for operators is fixed', async () => {
        inertia.page.props = { translations: {} };
        app = mount(SignIn as Component<Record<string, unknown>>, {
            target: document.body,
            props: { mfa: { everybody: false } },
        });
        flushSync();
        await tick();

        const [everybody, operators] = [
            ...document.querySelectorAll<HTMLInputElement>(
                'input[type="checkbox"]',
            ),
        ];
        const save = document.querySelector<HTMLButtonElement>(
            'button[type="submit"]',
        )!;
        expect(everybody.checked).toBe(false);
        expect(operators.checked && operators.disabled).toBe(true);
        expect(save.disabled).toBe(true);

        everybody.click();
        flushSync();
        expect(save.disabled).toBe(false);
        save.form!.requestSubmit();
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in',
            { mfa_everybody: true },
            expect.anything(),
        );
        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
    });
});
