// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: RecoveryCodes } = await import('./RecoveryCodes.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown>): Promise<void> {
    inertia.page.props = { translations: {} };
    app = mount(RecoveryCodes as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Recovery codes', () => {
    const codes = ['abcde-fghjk', 'mnpqr-stuvw'];

    it('shows a new set once, with copy and a text file', async () => {
        const copy = vi.fn(async () => {});
        await render({ codes, remaining: 10, total: 10, copy });
        expect(
            [...document.querySelectorAll('code')].map((c) => c.textContent),
        ).toEqual(codes);
        const download =
            document.querySelector<HTMLAnchorElement>('a[download]')!;
        expect(decodeURIComponent(download.href)).toContain(
            'abcde-fghjk\nmnpqr-stuvw',
        );

        const copyButton = [...document.querySelectorAll('button')].find(
            (b) => b.textContent === 'account.codes.copy',
        )!;
        copyButton.click();
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        expect(copy).toHaveBeenCalledWith(
            expect.stringContaining('mnpqr-stuvw'),
        );
        expect(copyButton.textContent).toBe('account.codes.copied');
    });

    it('keeps the copy label when the clipboard refuses', async () => {
        await render({
            codes,
            remaining: 10,
            total: 10,
            copy: vi.fn(async () => Promise.reject(new Error('no'))),
        });
        const copyButton = [...document.querySelectorAll('button')].find(
            (b) => b.textContent === 'account.codes.copy',
        )!;
        copyButton.click();
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        expect(copyButton.textContent).toBe('account.codes.copy');
    });

    it('shows only the count on any later visit', async () => {
        await render({ codes: null, remaining: 7, total: 10 });
        expect(document.querySelector('code')).toBeNull();
        expect(document.body.textContent).toContain('account.codes.left');
        expect(document.body.textContent).toContain('account.codes.shown_once');
    });
});
