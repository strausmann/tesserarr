// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';
import de from '../../../lang/de.json';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: PasswordInput } = await import('./PasswordInput.svelte');

let app: ReturnType<typeof mount> | undefined;

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the password field', () => {
    it('names its button in the language of the page', () => {
        inertia.page.props = { translations: de };
        app = mount(PasswordInput as Component, { target: document.body });
        flushSync();
        const button = document.querySelector('button')!;

        expect(button.getAttribute('aria-label')).toBe(de['password.show']);
        button.click();
        flushSync();
        expect(button.getAttribute('aria-label')).toBe(de['password.hide']);
    });
});
