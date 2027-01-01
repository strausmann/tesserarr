// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import { describe, expect, it } from 'vitest';
import AppHead from './AppHead.svelte';

describe('AppHead', () => {
    it('names the tab without the soft hyphens of a long title', () => {
        const app = mount(AppHead, {
            target: document.body,
            props: { title: 'Ver\u00adbin\u00addungen' },
        });
        flushSync();

        expect(document.title).toMatch(/^Verbindungen - /);
        void unmount(app);
    });
});
