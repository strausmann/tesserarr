// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { toast } from 'svelte-sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import de from '../../../../../lang/de.json';

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: { props: { translations: de }, url: '/' },
}));

const { default: Sonner } = await import('./Sonner.svelte');

let app: ReturnType<typeof mount> | undefined;

beforeEach(() => {
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
    }));
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    document.body.innerHTML = '';
});

describe('the toaster', () => {
    it('names its region and the close button in the language of the interface', async () => {
        app = mount(Sonner as Component<Record<string, unknown>>, {
            target: document.body,
            props: { closeButton: true },
        });
        flushSync();
        toast.error('x');
        await tick();
        await new Promise((resolve) => setTimeout(resolve, 50));

        expect(
            document.querySelector('section')?.getAttribute('aria-label'),
        ).toBe('Benachrichtigungen alt+T');
        expect(
            document
                .querySelector('[data-close-button]')
                ?.getAttribute('aria-label'),
        ).toBe('Meldung schließen');
    });
});
