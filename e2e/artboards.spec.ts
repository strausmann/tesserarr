// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { unreachableStates } from './support/artboard';
import { artboards } from './support/artboards';
import { gatedViews } from './support/views';

// The artboard expectations of docs/designs/0.1.0 are data that UI tasks take
// into gatedViews later. These checks need no browser: they keep the data
// consistent before any view uses it.

test.describe('artboard expectations', () => {
    test('name every artboard once', () => {
        const names = artboards.map((a) => a.artboard);
        expect(names.filter((n, i) => names.indexOf(n) !== i)).toEqual([]);
    });

    for (const artboard of artboards) {
        test(`${artboard.artboard} keys inState only by its own states`, () => {
            expect(
                unreachableStates(artboard),
                `inState of ${artboard.artboard} names a state missing from expect.states`,
            ).toEqual([]);
        });
    }
});

// The additions to the approved artboards (issue #174): the table in the README of the designs, the `additions` of the
// specs and the views that check them have to say the same.
test.describe('additions to the approved artboards', () => {
    const readme = readFileSync(
        new URL('../docs/designs/0.1.0/README.md', import.meta.url),
        'utf8',
    );
    const table = readme
        .split('## Additions to the approved artboards')[1]
        .split('\n## ')[0];
    // A row: | artboards | added control (German label) | setting | decided | issue |
    const rows = table
        .split('\n')
        .filter((line) => line.startsWith('| `'))
        .map((line) => line.split('|').map((cell) => cell.trim()));
    const labels = rows.map((cells) => /`([^`]+)`/.exec(cells[2])![1]);
    const named = rows.map((cells) =>
        [...cells[1].matchAll(/`([^`]+\.dc\.html)`/g)].map((m) => m[1]),
    );
    const added = artboards.flatMap((spec) =>
        (spec.additions ?? []).map((control) => ({
            spec,
            label: control.slice(control.indexOf(':') + 1),
        })),
    );

    test('the README table has a row', () => {
        expect(rows.length).toBeGreaterThan(0);
    });

    test('every addition of a spec is in the README table, under its artboard', () => {
        for (const { spec, label } of added) {
            const row = labels.indexOf(label);
            expect(
                row,
                `${label} of ${spec.artboard} is not in the README table`,
            ).toBeGreaterThanOrEqual(0);
            expect(
                named[row],
                `${label} is not listed under ${spec.artboard}`,
            ).toContain(spec.artboard);
        }
    });

    test('every row of the README table is an addition of a spec', () => {
        labels.forEach((label, row) => {
            for (const artboard of named[row]) {
                const spec = artboards.find(
                    (candidate) => candidate.artboard === artboard,
                );
                expect(
                    spec,
                    `${artboard} of the README table is no artboard`,
                ).toBeDefined();
                expect(
                    spec!.additions?.map((control) =>
                        control.slice(control.indexOf(':') + 1),
                    ),
                    `${artboard} does not list ${label} in additions`,
                ).toContain(label);
            }
        });
    });

    test('a view takes every spec that lists additions', () => {
        for (const { spec } of added) {
            expect(
                gatedViews.some((view) => view.artboard === spec.artboard),
                `no view checks the additions of ${spec.artboard}`,
            ).toBe(true);
        }
    });
});
