// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { keyboardCases } from './support/keyboard-cases';
import {
    findUsages,
    problems as surfaceProblems,
} from './support/keyboard-surfaces';
import { tree } from './support/probe-tree';
import { buildGraph, reachable } from './support/source-graph';
import { problems } from './support/unused-components';

// Guards over the source of the interface, no browser. The first test is the guard itself on the real tree; the
// others are probes: small trees built here, each with the way round the guard that was found by hand, so a
// guard that stops seeing it goes red (see also the probes of the keyboard guard in keyboard.spec.ts).

const root = new URL('..', import.meta.url).pathname;

// A page that reaches a surface the keyboard cases must cover, every way the review found round the guard of the
// first version (issue #11): the guard works on the import graph and per usage, not per file or per spelling.
const page = (script: string, markup: string) =>
    `<script lang="ts">\n${script}\n</script>\n${markup}`;

test.describe('every dialog, search field and combobox is found', () => {
    test('on the real tree: the usages the cases name, and nothing else', () => {
        const found = findUsages(root).map((usage) => usage.id);
        expect(found.length).toBeGreaterThanOrEqual(30);
        expect(
            surfaceProblems(
                root,
                keyboardCases.flatMap((kase) => kase.covers),
            ),
        ).toEqual([]);
    });

    test('a dialog through a barrel of the shadcn directory', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `import * as Dialog from '@/components/ui/dialog';`,
                `<Dialog.Root><Dialog.Content title={t('x.title')}></Dialog.Content></Dialog.Root>`,
            ),
            'resources/js/components/ui/dialog/index.ts': `export { default as Root } from './Root.svelte';`,
            'resources/js/components/ui/dialog/Root.svelte': '<div></div>',
        });
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([
            'resources/js/pages/Home.svelte#dialog:n1',
        ]);
    });

    test('a dialog through a relative import with double quotes and no extension', () => {
        const dir = tree({
            'resources/js/pages/admin/Home.svelte': page(
                `import Box from "../../components/ui/Dialog";`,
                `<Box open title={t('home.dialog')}></Box>`,
            ),
            'resources/js/components/ui/Dialog.svelte': '<div></div>',
        });
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([
            'resources/js/pages/admin/Home.svelte#dialog:home.dialog',
        ]);
    });

    test('a native list, a listbox, a datalist, and a popover of bits-ui', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `import { Popover } from 'bits-ui';`,
                [
                    '<select aria-label={t("home.pick")}></select>',
                    '<div role="listbox"></div>',
                    '<datalist id="d"></datalist>',
                    '<Popover.Root></Popover.Root>',
                ].join('\n'),
            ),
        });
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([
            'resources/js/pages/Home.svelte#combobox:home.pick',
            'resources/js/pages/Home.svelte#combobox:n2',
            'resources/js/pages/Home.svelte#combobox:n3',
            'resources/js/pages/Home.svelte#popover:n4',
        ]);
    });

    test('a dialog through a re-export outside the dialog directory, also through a second module', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `import { Modal as Box } from '@/lib/again';`,
                `<Box title={t('home.modal')}></Box>`,
            ),
            'resources/js/lib/modal.ts': `export { default as Modal } from '@/components/ui/Dialog.svelte';`,
            'resources/js/lib/again.ts': `export { Modal } from './modal';`,
            'resources/js/components/ui/Dialog.svelte': '<div></div>',
        });
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([
            'resources/js/pages/Home.svelte#dialog:home.modal',
        ]);
    });

    test('a dialog loaded with a dynamic import is named, with the reason', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `const Lazy = import('@/components/ui/Dialog.svelte');`,
                `{#await Lazy then module}<module.default title="x"></module.default>{/await}`,
            ),
            'resources/js/components/ui/Dialog.svelte': '<div></div>',
        });
        const id = 'resources/js/pages/Home.svelte#dialog:dynamic';
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([id]);
        expect(surfaceProblems(dir, [])).toEqual([
            expect.stringContaining('loaded with a dynamic import'),
        ]);
        expect(surfaceProblems(dir, [id])).toEqual([]);
    });

    test('a native dialog, role="dialog" and an input with a list', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                '',
                [
                    '<dialog aria-label={t("home.native")}></dialog>',
                    '<div role="dialog" aria-label={t("home.role")}></div>',
                    '<div role="alertdialog"></div>',
                    '<input list="choices" aria-label={t("home.list")} />',
                ].join('\n'),
            ),
        });
        expect(findUsages(dir).map((usage) => usage.id)).toEqual([
            'resources/js/pages/Home.svelte#dialog:home.native',
            'resources/js/pages/Home.svelte#dialog:home.role',
            'resources/js/pages/Home.svelte#dialog:n3',
            'resources/js/pages/Home.svelte#combobox:home.list',
        ]);
    });

    test('a second dialog in a file that already has one is a usage of its own', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `import Dialog from '@/components/ui/Dialog.svelte';`,
                `<Dialog title={t('home.first')}></Dialog>\n<Dialog title={t('home.second')}></Dialog>`,
            ),
            'resources/js/components/ui/Dialog.svelte': '<div></div>',
        });
        const first = 'resources/js/pages/Home.svelte#dialog:home.first';
        expect(surfaceProblems(dir, [first])).toEqual([
            expect.stringContaining(
                'resources/js/pages/Home.svelte#dialog:home.second is a dialog',
            ),
        ]);
    });

    test('a comment, a script and a file no page reaches are not usages', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': page(
                `// <select> in a script\nconst note = '<datalist>';`,
                `<!-- <select></select> -->\n<p>plain</p>`,
            ),
            'resources/js/components/Lost.svelte': '<select></select>',
        });
        expect(findUsages(dir)).toEqual([]);
    });

    test('names a covered usage that is gone', () => {
        const dir = tree({
            'resources/js/pages/Home.svelte': '<p>plain</p>',
        });
        expect(
            surfaceProblems(dir, [
                'resources/js/pages/Home.svelte#dialog:gone',
            ]),
        ).toEqual([
            'a keyboard case covers resources/js/pages/Home.svelte#dialog:gone, which is no dialog, search field or combobox of the source',
        ]);
    });
});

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
