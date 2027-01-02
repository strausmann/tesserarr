// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { refusals } from '@/lib/refusals.svelte';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: TotpSetup } = await import('./TotpSetup.svelte');

let app: ReturnType<typeof mount> | undefined;
let confirm: () => Response;

const settle = async () => {
    for (let i = 0; i < 8; i++) {
        await new Promise((r) => setTimeout(r, 0));
        await tick();
    }
    flushSync();
};

const field = () =>
    document.querySelector<HTMLInputElement>('[role="dialog"] input')!;
const own = () =>
    document.querySelector('[role="dialog"] .tr-error[role="alert"]');

async function send(code: string): Promise<void> {
    field().value = code;
    field().dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
    document.querySelector<HTMLButtonElement>('button[type="submit"]')!.focus();
    document.querySelector('form')!.requestSubmit();
    await settle();
}

beforeEach(async () => {
    document.body.innerHTML = '';
    // No translations: every text shows its key.
    inertia.page.props = { translations: {} };
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            if (url.endsWith('two-factor-qr-code')) {
                return new Response(JSON.stringify({ svg: '<svg/>' }));
            }
            if (url.endsWith('two-factor-secret-key')) {
                return new Response(JSON.stringify({ secretKey: 'ABCDEF' }));
            }

            return url.endsWith('confirmed-two-factor-authentication')
                ? confirm()
                : new Response('{}');
        }),
    );
    app = mount(TotpSetup as Component<Record<string, unknown>>, {
        target: document.body,
        props: { open: true, replace: false, ondone: () => {} },
    });
    await settle();
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.unstubAllGlobals();
});

describe('a refused first code', () => {
    it('gets the focus at its field and is emptied', async () => {
        confirm = () =>
            new Response(
                JSON.stringify({ errors: { code: ['Wrong code.'] } }),
                { status: 422 },
            );

        await send('000000');

        expect(field().getAttribute('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe(field());
        expect(field().value).toBe('');
    });

    it.each([
        ['the rate limit', 429],
        ['a fault of the server', 500],
    ])(
        'is not called wrong for %s: the message stands alone and the code stays',
        async (_, status) => {
            confirm = () => new Response('{}', { status });

            await send('000000');

            expect(field().getAttribute('aria-invalid')).not.toBe('true');
            expect(field().value).toBe('000000');
            expect(own()?.textContent).toBeTruthy();
            expect(refusals.shown).toEqual([]);
        },
    );
});
