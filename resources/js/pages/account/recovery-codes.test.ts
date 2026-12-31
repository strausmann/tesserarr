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

    const settle = async () => {
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        await tick();
    };

    it('fetches a waiting set once into its own state, with copy and a text file', async () => {
        const copy = vi.fn(async () => {});
        const fetchCodes = vi.fn(async () => codes);
        await render({
            waiting: true,
            remaining: 10,
            total: 10,
            copy,
            fetchCodes,
        });
        await settle();
        expect(fetchCodes).toHaveBeenCalledOnce();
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
            waiting: true,
            remaining: 10,
            total: 10,
            copy: vi.fn(async () => Promise.reject(new Error('no'))),
            fetchCodes: async () => codes,
        });
        await settle();
        const copyButton = [...document.querySelectorAll('button')].find(
            (b) => b.textContent === 'account.codes.copy',
        )!;
        copyButton.click();
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        expect(copyButton.textContent).toBe('account.codes.copy');
    });

    it('says that the codes are loading while the fetch runs', async () => {
        await render({
            waiting: true,
            fetchCodes: () => new Promise(() => {}),
        });
        expect(document.body.textContent).toContain('account.codes.loading');
    });

    const click = async (text: string) => {
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.trim() === text)!
            .click();
        await settle();
    };

    it('says that the new codes did not arrive, and gets them on a second try', async () => {
        const fetchCodes = vi
            .fn()
            .mockResolvedValueOnce('failed')
            .mockResolvedValue(codes);
        await render({ waiting: true, remaining: 10, total: 10, fetchCodes });
        await settle();
        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'account.codes.load_failed',
        );
        expect(document.body.textContent).not.toContain('account.codes.left');

        await click('account.codes.retry');

        expect(document.querySelectorAll('code')).toHaveLength(2);
        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('says that new codes are needed when the second try finds nothing', async () => {
        const fetchCodes = vi
            .fn()
            .mockResolvedValueOnce('failed')
            .mockResolvedValue(null);
        await render({ waiting: true, remaining: 10, total: 10, fetchCodes });
        await settle();

        await click('account.codes.retry');

        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'account.codes.lost',
        );
        expect(document.body.textContent).not.toContain(
            'account.codes.shown_once',
        );
    });

    it('fetches nothing when no set waits, and shows the count when the set was taken already', async () => {
        const fetchCodes = vi.fn(async () => null);
        await render({ waiting: false, remaining: 7, total: 10, fetchCodes });
        expect(fetchCodes).not.toHaveBeenCalled();
        void unmount(app!);
        await render({ waiting: true, remaining: 7, total: 10, fetchCodes });
        await settle();
        expect(document.querySelector('code')).toBeNull();
        expect(document.body.textContent).toContain('account.codes.left');
        expect(document.body.textContent).toContain('account.codes.shown_once');
    });

    it('copies all codes over plain http, where the browser has no clipboard object', async () => {
        const exec = vi.fn(() => true);
        Object.defineProperty(document, 'execCommand', {
            configurable: true,
            value: exec,
        });
        vi.stubGlobal('navigator', {});
        await render({
            waiting: true,
            remaining: 10,
            total: 10,
            fetchCodes: async () => codes,
        });
        await settle();
        const copyButton = [...document.querySelectorAll('button')].find(
            (b) => b.textContent === 'account.codes.copy',
        )!;
        copyButton.click();
        await settle();
        vi.unstubAllGlobals();

        expect(exec).toHaveBeenCalledWith('copy');
        expect(copyButton.textContent).toBe('account.codes.copied');
    });
});
