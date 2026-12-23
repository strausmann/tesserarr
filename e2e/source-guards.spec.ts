// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { tree } from './support/probe-tree';
import { buildGraph, reachable } from './support/source-graph';
import { problems } from './support/unused-components';

// Guards over the source of the interface, no browser. The first test is the guard itself on the real tree; the
// others are probes: small trees built here, each with the way round the guard that was found by hand, so a
// guard that stops seeing it goes red (see also the probes of the keyboard guard in keyboard.spec.ts).

const root = new URL('..', import.meta.url).pathname;

test.describe('no component without a user', () => {
    test('every component and layout is reached from a page, or is planned', () => {
        expect(problems(root)).toEqual([]);
    });

    test('names a component nobody imports', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': `<script lang="ts">import Used from '@/components/Used.svelte';</script><Used />`,
            'resources/js/components/Used.svelte': '<p>used</p>',
            'resources/js/components/Orphan.svelte': '<p>orphan</p>',
        });
        expect(problems(dir, {})).toEqual([
            expect.stringContaining(
                'resources/js/components/Orphan.svelte is imported by no page',
            ),
        ]);
    });

    test('follows a barrel, a relative import, double quotes and a missing extension', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': [
                '<script lang="ts">',
                `import * as Kit from "@/components/ui/kit";`,
                `import Plain from "../components/Plain";`,
                '</script>',
            ].join('\n'),
            'resources/js/components/ui/kit/index.ts': `export { default as Root } from './Root.svelte';`,
            'resources/js/components/ui/kit/Root.svelte': '<p>root</p>',
            'resources/js/components/ui/kit/Unused.svelte':
                '<p>unused part of the kit</p>',
            'resources/js/components/Plain.svelte': '<p>plain</p>',
        });
        const used = reachable(buildGraph(dir));
        expect(used.has('resources/js/components/ui/kit/Root.svelte')).toBe(
            true,
        );
        expect(used.has('resources/js/components/Plain.svelte')).toBe(true);
        expect(problems(dir, {})).toEqual([
            expect.stringContaining(
                'resources/js/components/ui/kit/Unused.svelte is imported by no page',
            ),
        ]);
    });

    test('names a planned component that a page uses by now, and one that is gone', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': `<script lang="ts">import S from '@/components/ui/SearchDialog.svelte';</script><S />`,
            'resources/js/components/ui/SearchDialog.svelte': '<p>search</p>',
        });
        const found = problems(dir, {
            'resources/js/components/ui/SearchDialog.svelte': 'planned',
            'resources/js/components/ui/Collapsible.svelte': 'planned',
        });
        expect(found).toEqual([
            expect.stringContaining(
                'PLANNED lists resources/js/components/ui/SearchDialog.svelte, which a page uses by now',
            ),
            expect.stringContaining(
                'PLANNED lists resources/js/components/ui/Collapsible.svelte, which does not exist',
            ),
        ]);
    });
});
