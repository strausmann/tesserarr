// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { page } from './profile-page.test-support.svelte';

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: (await import('./profile-page.test-support.svelte')).page,
}));

const { default: Profile } = await import('./Profile.svelte');

let app: ReturnType<typeof mount> | undefined;

const answer = (errors: Record<string, string>) => ({
    translations: {},
    errors,
    auth: { user: { username: 'alice', display_name: 'Alice' } },
});
const field = (id: string) => document.getElementById(id) as HTMLInputElement;
const type = (id: string, value: string): void => {
    field(id).value = value;
    field(id).dispatchEvent(new Event('input', { bubbles: true }));
};

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('the profile form', () => {
    it('keeps what was typed when the server answers with the account as it was', () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        page.props = answer({});
        app = mount(Profile as Component, { target: document.body });
        flushSync();
        type('username', 'bob');
        type('display_name', 'Bob B.');
        flushSync();

        page.props = answer({ username: 'taken' });
        flushSync();

        expect(field('username').value).toBe('bob');
        expect(field('display_name').value).toBe('Bob B.');
    });
});
