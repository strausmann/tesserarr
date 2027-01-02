// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { router } from '@inertiajs/svelte';
import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { page } from './profile-page.test-support.svelte';

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: (await import('./profile-page.test-support.svelte')).page,
}));

const { default: Profile } = await import('./Profile.svelte');
const { default: Heading } = await import('@/components/Heading.svelte');

let app: ReturnType<typeof mount> | undefined;

const answer = (
    errors: Record<string, string>,
    user = { username: 'alice', display_name: 'Alice' as string | null },
) => ({ translations: {}, errors, auth: { user } });
const field = (id: string) => document.getElementById(id) as HTMLInputElement;
const type = (id: string, value: string): void => {
    field(id).value = value;
    field(id).dispatchEvent(new Event('input', { bubbles: true }));
};
const render = (props: Record<string, unknown>): void => {
    page.props = props;
    app = mount(Profile as Component, { target: document.body });
    flushSync();
};

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.restoreAllMocks();
});

describe('the profile form', () => {
    it('keeps what was typed when the server answers with the account as it was', () => {
        render(answer({}));
        type('username', 'bob');
        type('display_name', 'Bob B.');
        flushSync();

        page.props = answer({ username: 'taken' });
        flushSync();

        expect(field('username').value).toBe('bob');
        expect(field('display_name').value).toBe('Bob B.');
    });

    it('shows what the server made of the input once it is saved', async () => {
        vi.spyOn(router, 'visit').mockImplementation((_, options) => {
            page.props = answer({}, { username: 'bob', display_name: null });
            options?.onSuccess?.(page as never);
        });
        render(answer({}, { username: 'alice', display_name: null }));
        expect(field('display_name').value).toBe('');
        type('username', 'BOB');
        type('display_name', '  ');
        flushSync();

        document.querySelector('form')!.requestSubmit();
        await tick();
        flushSync();

        expect(field('username').value).toBe('bob');
        expect(field('display_name').value).toBe('');
    });
});

describe('a refused profile', () => {
    it('ties each message to its field', async () => {
        vi.spyOn(router, 'visit').mockImplementation((_, options) => {
            options?.onError?.({
                username: 'taken',
                display_name: 'too long',
            });
        });
        render(answer({}));

        document.querySelector('form')!.requestSubmit();
        await tick();
        flushSync();

        for (const [id, message] of [
            ['username', 'username-error'],
            ['display_name', 'display-name-error'],
        ] as const) {
            expect(field(id).getAttribute('aria-invalid')).toBe('true');
            expect(field(id).getAttribute('aria-describedby')).toBe(message);
        }
        expect(
            document.getElementById('username-error')!.textContent,
        ).toContain('taken');
        expect(
            document.getElementById('display-name-error')!.textContent,
        ).toContain('too long');
    });
});

describe('the heading', () => {
    it('stands without a description', () => {
        app = mount(Heading as Component<Record<string, unknown>>, {
            target: document.body,
            props: { title: 'Title alone' },
        });
        flushSync();

        expect(document.querySelector('h2')!.textContent).toContain(
            'Title alone',
        );
        expect(document.querySelector('p')).toBeNull();
    });
});
