// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';

// A layout without the DoorDialog leaves a refused form of its pages without a word (lib/door.svelte.ts keeps
// Inertia's error window closed). Every layout brings it exactly once, itself or through the layout it renders;
// where nothing may open (STAY in door.svelte.ts) the dialog is there and stays closed. This reads source text: it
// cannot see a dialog mounted through another name or a re-export.
const layouts = import.meta.glob<string>('./**/*.svelte', {
    query: '?raw',
    import: 'default',
    eager: true,
});
const pages = import.meta.glob<string>(['../pages/**/*.svelte', '../app.ts'], {
    query: '?raw',
    import: 'default',
    eager: true,
});

/** Never the frame of a page on their own, only inside another layout. */
const INNER = [
    // app.ts nests it in AppLayout.
    './settings/Layout.svelte',
    // AuthLayout wraps it.
    './auth/AuthSimpleLayout.svelte',
];

/** How often the layout `file` mounts the dialog, counting the layouts it imports. */
function dialogs(file: string): number {
    const source = layouts[file];
    const own = source.match(/<DoorDialog[\s/>]/g)?.length ?? 0;

    return [...source.matchAll(/from '@\/layouts\/([^']+\.svelte)'/g)].reduce(
        (sum, [, imported]) => sum + dialogs(`./${imported}`),
        own,
    );
}

describe('the dialog of the second factor', () => {
    it.each(Object.keys(layouts).filter((file) => !INNER.includes(file)))(
        'is mounted exactly once by %s',
        (file) => {
            expect(dialogs(file)).toBe(1);
        },
    );

    it('has inner layouts that no page takes as its frame', () => {
        for (const inner of INNER) {
            expect(layouts).toHaveProperty([inner]);
        }
        const direct = Object.entries(pages)
            .filter(([, source]) =>
                source.includes('@/layouts/auth/AuthSimpleLayout.svelte'),
            )
            .map(([file]) => file);

        expect(direct).toEqual([]);
        expect(pages['../app.ts']).toContain('[AppLayout, SettingsLayout]');
        expect(pages['../app.ts'].match(/\bSettingsLayout\b/g)).toHaveLength(2);
    });
});
