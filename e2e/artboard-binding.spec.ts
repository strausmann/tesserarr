// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs';
import { expect, test } from './support/test';
import { artboards } from './support/artboards';
import { bindingProblems, bindings } from './support/bindings';
import type { Binding } from './support/bindings';
import { detailViews } from './support/detail-views';
import { gatedViews } from './support/views';

// Every artboard is held against a real page, or deferred with a version and a reference (issue #285). The table is
// e2e/support/bindings.ts. These tests need no browser and no instance: they read the sources.

const specSources = Object.fromEntries(
    [
        'e2e/app-shell.spec.ts',
        'e2e/artboard-open-boards.spec.ts',
        'e2e/catalog-filled.spec.ts',
        'e2e/plex-settings.spec.ts',
        'e2e/setup.spec.ts',
    ].map((file) => [file, readFileSync(file, 'utf8')]),
);

const views = [...gatedViews, ...detailViews];

const problems = (table: Record<string, Binding>, list = artboards) =>
    bindingProblems(table, list, views, specSources);

test('every artboard is bound to a page and a size, or deferred with a version and a reference', () => {
    expect(problems(bindings)).toEqual([]);
});

test('an artboard without an entry turns it red', () => {
    const { 'Catalog-Phone.dc.html': _gone, ...rest } = bindings;

    expect(problems(rest).join('\n')).toContain(
        'Catalog-Phone.dc.html has no entry',
    );
});

test('a new artboard in index.ts without an entry turns it red', () => {
    const fresh = {
        ...artboards[0],
        artboard: 'Brand-New.dc.html',
    };

    expect(problems(bindings, [...artboards, fresh]).join('\n')).toContain(
        'Brand-New.dc.html has no entry',
    );
});

test('an entry for no artboard turns it red', () => {
    expect(
        problems({
            ...bindings,
            'Gone.dc.html': { view: 'Login', viewport: 'desktop' },
        }).join('\n'),
    ).toContain('Gone.dc.html has an entry but is no artboard');
});

test('a phone artboard bound to a view of every width, or at desktop size, turns it red', () => {
    expect(
        problems({
            ...bindings,
            'Catalog-Phone.dc.html': { view: 'Catalog', viewport: 'phone' },
        }).join('\n'),
    ).toContain('Catalog-Phone.dc.html');
    expect(
        problems({
            ...bindings,
            'Catalog-Phone.dc.html': {
                view: 'Catalog (phone)',
                viewport: 'desktop',
            },
        }).join('\n'),
    ).toContain('is drawn for phone but bound at desktop');
});

test('a view that is not there turns it red', () => {
    expect(
        problems({
            ...bindings,
            'Catalog.dc.html': { view: 'No such view', viewport: 'desktop' },
        }).join('\n'),
    ).toContain('"No such view" is not in gatedViews');
});

test('an element the view does not check, and the omission does not name, turns it red', () => {
    const trimmed = gatedViews.map((view) =>
        view.name === 'Catalog (phone)'
            ? {
                  ...view,
                  expect: { ...view.expect, controls: [] },
              }
            : view,
    );

    expect(
        bindingProblems(bindings, artboards, trimmed, specSources).join('\n'),
    ).toContain('"button:Suche öffnen" is neither checked');
});

test('an omission needs a version and a reference, and one the view checks anyway is stale', () => {
    const named = problems({
        ...bindings,
        'Login.dc.html': {
            view: 'Login',
            viewport: 'desktop',
            omit: [
                { item: 'button:Mit Plex anmelden', until: 'later', ref: '' },
                {
                    item: 'button:Anmelden',
                    until: '0.1.0',
                    ref: 'x',
                },
            ],
        },
    }).join('\n');

    expect(named).toContain('has no version');
    expect(named).toContain('has no reference');
    expect(named).toContain('is omitted but the view checks it');
});

test('an omission that says "checked elsewhere" turns red when the view there does not expect the element', () => {
    const bound = (checkedBy: { view: string } | { spec: string }) =>
        problems({
            ...bindings,
            'Shares.dc.html': {
                view: 'Media shares',
                viewport: 'desktop',
                omit: [{ item: 'Ordner durchsuchen', checkedBy }],
            },
        }).join('\n');

    // A view without any expectation, a view that expects other things, no such view, a spec that says nothing of it.
    expect(bound({ view: 'User detail' })).toContain(
        'on the view "User detail", which does not expect "Ordner durchsuchen"',
    );
    expect(bound({ view: 'Users' })).toContain('which does not expect');
    expect(bound({ view: 'No such view' })).toContain(
        'which is not in gatedViews',
    );
    expect(bound({ spec: 'e2e/setup.spec.ts' })).toContain(
        'which does not check "Ordner durchsuchen"',
    );
    expect(bound({ view: 'Rules of a share' })).not.toContain(
        '"Ordner durchsuchen" is said',
    );
});

test('a state of a board that no view enters and nothing names turns it red', () => {
    const emptyOnly = gatedViews.map((view) =>
        view.name === 'Users'
            ? {
                  ...view,
                  expect: { ...view.expect, states: ['empty' as const] },
              }
            : view,
    );

    expect(
        bindingProblems(bindings, artboards, emptyOnly, specSources).join('\n'),
    ).toContain('"table:Offene Einladungen" is neither checked');
});

test('a detail view that no longer expects what its artboard draws turns it red', () => {
    const gone = ['Connection detail', 'Connection detail (Syncthing)'];
    const emptied = views.map((view) =>
        gone.includes(view.name)
            ? { ...view, expect: { ...view.expect, controls: [] } }
            : view,
    );
    const red = bindingProblems(bindings, artboards, emptied, specSources).join(
        '\n',
    );

    expect(red).toContain(
        'Connection-Edit.dc.html: "button:Verbindung testen" is neither checked',
    );
    expect(red).toContain(
        'Connection-Edit-Syncthing.dc.html: "switch:Nur mit Problemen" is neither checked',
    );
});

test('a deferral without a version, a reference or a reason, or an expired one, turns it red', () => {
    const flawed = problems({
        ...bindings,
        'Users.dc.html': { deferred: { until: 'soon', ref: '', reason: '' } },
        'Roles.dc.html': {
            deferred: { until: '0.0.9', ref: 'x', reason: 'y' },
        },
    }).join('\n');

    expect(flawed).toContain('"soon" is no version');
    expect(flawed).toContain('names where it is recorded');
    expect(flawed).toContain('says why');
    expect(flawed).toContain('the deferral has expired');
});
