// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * The UI gate (e2e/support/gate.ts) does not count the tab stops of the app
 * frame against the limit of a view, and it takes every element under the
 * marker below for frame. So the marker may stand in exactly one place:
 * AppSidebarLayout.svelte (skip link, top bar, sidebar). A page that put it
 * on a container of its own would take its controls out of the limit of the
 * view without anyone noticing.
 *
 * This is a search of the source text, not a test of behaviour: it cannot tell
 * the attribute from the same word in a comment or a string. It is the only
 * way to say "nowhere else" (a rendered page shows only itself), and the
 * message names file and line so a hit in a comment is found at once.
 */
const MARKER = 'data-gate' + '-frame';
const LAYOUT = 'resources/js/layouts/app/AppSidebarLayout.svelte';
const root = join(import.meta.dirname, '..', '..', '..', '..');

function files(dir: string): string[] {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        return entry.isDirectory() ? files(path) : [path];
    });
}

/** "file:line" of every use of the marker outside the allowed file. */
function misplaced(sources: Record<string, string>, allowed: string): string[] {
    return Object.entries(sources).flatMap(([file, text]) =>
        file === allowed
            ? []
            : text
                  .split('\n')
                  .flatMap((line, index) =>
                      line.includes(MARKER) ? [`${file}:${index + 1}`] : [],
                  ),
    );
}

describe('the marker of the app frame in the UI gate', () => {
    const sources = Object.fromEntries(
        ['resources/js', 'resources/views', 'resources/css']
            .flatMap((dir) => files(join(root, dir)))
            .map((path) => [relative(root, path), readFileSync(path, 'utf8')]),
    );

    it('stands only in the layout of the app, and there it does', () => {
        // The test itself names the marker only in pieces.
        expect(misplaced(sources, LAYOUT)).toEqual([]);
        expect(sources[LAYOUT]).toContain(MARKER);
    });

    it('finds a page that sets the marker on a container of its own', () => {
        const page = `<section ${MARKER}>\n<button>x</button>\n</section>`;

        expect(
            misplaced(
                {
                    [LAYOUT]: MARKER,
                    'resources/js/pages/Evil.svelte': `<p>a</p>\n${page}`,
                },
                LAYOUT,
            ),
        ).toEqual(['resources/js/pages/Evil.svelte:2']);
    });
});
