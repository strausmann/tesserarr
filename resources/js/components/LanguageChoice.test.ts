// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/settings' },
    router: { patch: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: LanguageChoice } = await import('./LanguageChoice.svelte');

let app: ReturnType<typeof mount> | undefined;

function render(auth: unknown): void {
    inertia.page.props = { translations: {}, auth };
    app = mount(LanguageChoice as Component<Record<string, unknown>>, {
        target: document.body,
    });
    flushSync();
}

const radio = (value: string) =>
    document.querySelector<HTMLInputElement>(`input[value="${value}"]`)!;

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.patch.mockReset();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the language of the interface', () => {
    it('marks the language of the profile and stores another one', () => {
        render({ user: { locale: 'de' } });
        expect(radio('de').checked).toBe(true);

        radio('en').click();

        expect(inertia.router.patch).toHaveBeenCalledWith(
            '/settings/language',
            { locale: 'en' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('marks "as the browser says" without a stored language, and clears it that way', () => {
        render({ user: { locale: null } });
        expect(radio('').checked).toBe(true);

        radio('de').click();
        radio('').click();

        expect(inertia.router.patch).toHaveBeenLastCalledWith(
            '/settings/language',
            { locale: null },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('marks "as the browser says" when there is no account on the page', () => {
        render(undefined);

        expect(radio('').checked).toBe(true);
    });

    it.each(['a refused', 'an unanswered'])(
        'shows the stored language again after %s change',
        async () => {
            render({ user: { locale: 'de' } });
            radio('en').click();
            (
                inertia.router.patch.mock.calls[0][2] as {
                    onFinish: () => void;
                }
            ).onFinish();
            flushSync();

            expect(radio('de').checked).toBe(true);
            expect(radio('en').checked).toBe(false);
        },
    );
});
