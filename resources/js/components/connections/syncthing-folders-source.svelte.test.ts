// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import { afterEach, expect, it, vi } from 'vitest';
import type { FoldersAnswer } from '@/lib/connections';

const inertia = vi.hoisted(() => ({
    page: {
        props: {} as Record<string, unknown>,
        url: '/admin/connections/st',
    },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: SyncthingFolders } = await import('./SyncthingFolders.svelte');

let app: ReturnType<typeof mount> | undefined;

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    document.body.innerHTML = '';
});

const answer = (label: string): FoldersAnswer => ({
    ok: true,
    partial: false,
    truncated: false,
    folders: [
        {
            id: label,
            label,
            type: 'sendreceive',
            paused: false,
            state: 'idle',
            problem: false,
            need_bytes: 0,
            pull_errors: 0,
        },
    ],
});

it('asks no more once the page is left, also when a request was still on its way', async () => {
    vi.useFakeTimers();
    inertia.page.props = { translations: {}, errors: {} };
    let reply: (value: { pending: true }) => void = () => {};
    const load = vi.fn(
        () =>
            new Promise<{ pending: true }>((resolve) => {
                reply = resolve;
            }),
    );
    app = mount(SyncthingFolders, {
        target: document.body,
        props: { slug: 'st', load },
    });
    flushSync();
    expect(load).toHaveBeenCalledTimes(1);

    void unmount(app);
    app = undefined;
    reply({ pending: true });
    await vi.advanceTimersByTimeAsync(60_000);

    expect(load).toHaveBeenCalledTimes(1);
    vi.useRealTimers();
});

it('asks the instance again when the saved address changes, and shows the folders of the new one', async () => {
    inertia.page.props = { translations: {}, errors: {} };
    const load = vi.fn(async () =>
        answer(`from-call-${load.mock.calls.length}`),
    );
    const props = $state({ slug: 'st', source: 'http://old|', load });
    app = mount(SyncthingFolders, { target: document.body, props });
    await tick();
    await tick();
    expect(load).toHaveBeenCalledTimes(1);
    expect(document.body.textContent).toContain('from-call-1');

    props.source = 'http://new|';
    flushSync();
    await tick();
    await tick();

    expect(load).toHaveBeenCalledTimes(2);
    expect(document.body.textContent).toContain('from-call-2');
    expect(document.body.textContent).not.toContain('from-call-1');
});
