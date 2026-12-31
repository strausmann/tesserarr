// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import en from '../../../../lang/en.json';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/auth/header' },
    router: { post: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: HeaderSwitch } = await import('./HeaderSwitch.svelte');

let app: ReturnType<typeof mount> | undefined;

function open(portal: string | null = 'Alice Example'): void {
    app = mount(HeaderSwitch, {
        target: document.body,
        props: { current: 'Bob Example', portal },
    });
    flushSync();
}

const button = (): HTMLButtonElement => {
    const found = document.querySelector('button');

    if (!found) {
        throw new Error('no button');
    }

    return found;
};

describe('the question before the account changes', () => {
    beforeEach(() => {
        inertia.router.post.mockReset();
        inertia.page.props = { translations: en };
    });

    afterEach(() => {
        if (app) {
            void unmount(app);
            app = undefined;
        }

        document.body.innerHTML = '';
    });

    it('names both accounts and changes nothing by itself', () => {
        open();

        expect(document.body.textContent).toContain('Bob Example');
        expect(document.body.textContent).toContain('Alice Example');
        expect(document.querySelector('a')?.pathname).toBe('/');
        expect(inertia.router.post).not.toHaveBeenCalled();
    });

    it('leaves out a name the portal did not send', () => {
        open(null);

        expect(document.querySelectorAll('p')).toHaveLength(1);
    });

    it('posts once when confirmed and waits for the answer', () => {
        open();

        button().click();
        flushSync();
        button().click();

        expect(inertia.router.post).toHaveBeenCalledTimes(1);
        expect(inertia.router.post.mock.calls[0][0]).toBe(
            '/auth/header/switch',
        );

        // Refused or unreachable: the button works again.
        inertia.router.post.mock.calls[0][2].onFinish();
        flushSync();
        expect(button().disabled).toBe(false);
    });
});
