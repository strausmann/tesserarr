// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/admin/selftest' },
    router: { reload: vi.fn(), get: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: SelfTest } = await import('./SelfTest.svelte');

let app: ReturnType<typeof mount> | undefined;

const checks = [
    { id: 'database', status: 'ok', code: 'ok', params: {} },
    { id: 'worker', status: 'warn', code: 'sync', params: {} },
    {
        id: 'scheduler',
        status: 'fail',
        code: 'stale',
        params: { seconds: 301 },
    },
];

async function render(over: Record<string, unknown> = {}) {
    inertia.page.props = {
        translations: {
            'selftest.title': 'Self-test',
            'selftest.state.ok': 'In order',
            'selftest.state.warn': 'Warning',
            'selftest.state.fail': 'Failed',
            'selftest.status.fail': 'Something that is needed does not work.',
            'selftest.scheduler.stale': 'No run for :seconds s',
            'selftest.run_again': 'Check again',
            'selftest.running': 'Checking …',
        },
        errors: {},
    };
    app = mount(SelfTest as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            status: 'fail',
            checks,
            checked_at: '2026-12-15T10:00:00+00:00',
            ...over,
        },
    });
    flushSync();
    await tick();
}

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

describe('the self-test page', () => {
    it('shows one row per check with its state as a word and its sentence', async () => {
        await render();

        const rows = [...document.querySelectorAll('tr[data-check]')];
        expect(
            rows.map((r) => [
                r.getAttribute('data-check'),
                r.getAttribute('data-state'),
            ]),
        ).toEqual([
            ['database', 'ok'],
            ['worker', 'warn'],
            ['scheduler', 'fail'],
        ]);
        expect(rows[2].textContent).toContain('Failed');
        expect(rows[2].textContent).toContain('No run for 301 s');
    });

    it('says the overall result in words, with the counts', async () => {
        await render();

        const summary = document.querySelector('[role="status"]');
        expect(summary?.getAttribute('data-status')).toBe('fail');
        expect(summary?.textContent).toContain(
            'Something that is needed does not work.',
        );
    });

    it('asks the server again once, and shows that it is busy until it answers', async () => {
        await render();
        const button = document.querySelector('button') as HTMLButtonElement;

        button.click();
        button.click();
        flushSync();

        expect(inertia.router.reload).toHaveBeenCalledTimes(1);
        expect(button.disabled).toBe(true);
        expect(button.getAttribute('aria-busy')).toBe('true');

        const { onFinish } = inertia.router.reload.mock.calls[0][0] as {
            onFinish: () => void;
        };
        onFinish();
        flushSync();
        expect(button.disabled).toBe(false);
        expect(button.textContent?.trim()).toBe('Check again');
    });
});
