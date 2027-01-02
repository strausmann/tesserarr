// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { expect, it, vi } from 'vitest';

const opened = vi.hoisted(() => vi.fn());
vi.mock('@/lib/double-send', () => ({ dialogOpened: opened }));

const { default: Dialog } = await import('./Dialog.svelte');

it('tells that it was opened, so that what an earlier opening sent is given up', () => {
    const app = mount(Dialog as Component<Record<string, unknown>>, {
        target: document.body,
        props: { open: true, id: 'd1', label: 'x' },
    });
    flushSync();

    expect(opened).toHaveBeenCalledExactlyOnceWith('d1');
    void unmount(app);
});
