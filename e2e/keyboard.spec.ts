// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { serveFixtures } from './support/fixtures';
import { signInAs } from './support/gate';
import {
    expectInSight,
    expectReachable,
    installVisualViewport,
    keyboardModes,
    openKeyboard,
    prepareKeyboard,
    resetKeyboard,
} from './support/keyboard';
import { keyboardCases } from './support/keyboard-cases';
import type { Memo } from './support/keyboard-cases';
import { findSurfaces, kindsOf, problems } from './support/keyboard-surfaces';

// With the on-screen keyboard open, the focused field, its first option and
// the main buttons of a dialog stay in sight (CONTRIBUTING.md, "Web UI: the
// on-screen keyboard and inputs"). Every dialog, search and combobox of the
// interface has a case in e2e/support/keyboard-cases.ts; each case runs in
// every mode of keyboardModes. The guard below fails for one that has none.
// A real device check on Android/Chrome and iPhone/Safari stays part of the
// release acceptance.

const root = new URL('..', import.meta.url).pathname;

test.describe('the cases cover every dialog, search and combobox', () => {
    test('every file with a dialog, a search field or a combobox has a case', () => {
        expect(
            problems(
                root,
                keyboardCases.flatMap((kase) => kase.covers),
            ),
        ).toEqual([]);
    });

    test('finds the surfaces it is meant to find', () => {
        const found = findSurfaces(root).map((surface) => surface.file);
        expect(found).toEqual(
            expect.arrayContaining([
                'resources/js/pages/admin/Roles.svelte',
                'resources/js/pages/Catalog.svelte',
                'resources/js/pages/admin/Grants.svelte',
                'resources/js/pages/admin/settings/General.svelte',
            ]),
        );
        expect(found.length).toBeGreaterThanOrEqual(15);
    });

    test('reads a dialog, a search field and a combobox from a source', () => {
        expect(
            kindsOf(`import Dialog from '@/components/ui/Dialog.svelte';`),
        ).toEqual(['dialog']);
        expect(kindsOf('<input type="search" />')).toEqual(['search field']);
        expect(kindsOf('<select role="combobox"></select>')).toEqual([
            'combobox',
        ]);
        expect(kindsOf('<datalist id="a"></datalist>')).toEqual(['combobox']);
        expect(kindsOf('<input type="text" />')).toEqual([]);
    });

    test('names a surface without a case, a case for a file that is gone, and nothing else when all is covered', () => {
        const all = findSurfaces(root).map((surface) => surface.file);
        const without = all.filter(
            (file) => file !== 'resources/js/pages/admin/Roles.svelte',
        );
        expect(problems(root, without)).toEqual([
            expect.stringContaining(
                'resources/js/pages/admin/Roles.svelte holds a dialog',
            ),
        ]);
        expect(
            problems(root, [...all, 'resources/js/pages/Gone.svelte']),
        ).toEqual([
            'a keyboard case covers resources/js/pages/Gone.svelte, which does not exist',
        ]);
    });
});

test.describe('on-screen keyboard', () => {
    test.beforeEach(async ({ context, page }) => {
        await installVisualViewport(context);
        await serveFixtures(page);
    });

    for (const kase of keyboardCases) {
        for (const mode of keyboardModes) {
            test(`${kase.name}, ${mode.name}: field, first option and main buttons are in sight`, async ({
                page,
            }) => {
                const memo: Memo = {};
                await signInAs(page, kase.as);
                await page.goto(kase.path);
                try {
                    await kase.prepare?.(page, memo);
                    await prepareKeyboard(page, mode);
                    const seen = await kase.focus(page, memo);
                    await openKeyboard(page, mode);

                    if (seen.pan) {
                        await expectReachable(
                            seen.field,
                            'the focused field',
                            mode.kind,
                        );
                    } else {
                        await expectInSight(seen.field, 'the focused field');
                    }
                    if (seen.firstOption) {
                        await expectInSight(
                            seen.firstOption,
                            'the first option',
                        );
                    }
                    for (const [i, button] of seen.buttons.entries()) {
                        await expectInSight(button, `main button ${i + 1}`);
                    }
                    for (const [i, control] of (
                        seen.reachable ?? []
                    ).entries()) {
                        await expectReachable(
                            control,
                            `control ${i + 1}`,
                            mode.kind,
                        );
                    }
                } finally {
                    // Whatever the check found, give the data back at the normal screen size.
                    if (kase.cleanup) {
                        await resetKeyboard(page);
                        await kase.cleanup(page, memo);
                    }
                }
            });
        }
    }
});
