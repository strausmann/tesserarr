// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './artboards/spec';
import type { ArtboardState } from './views';
import type { GatedView } from './views';

/**
 * Where the expectation of every artboard is checked against a real page (issue #285). An expectation that no page
 * is held against is a promise nobody checks, so every artboard has exactly one entry here:
 *
 * - `view`: the name of a view of `gatedViews` or of `detailViews` (e2e/support/detail-views.ts). The view takes the artboard's headings and controls, also those of one
 *   state (`inState`), and runs at the artboard's own size: a phone artboard at 390 × 844 with touch. What it does not
 *   check is named in `omit`: with the view or spec that checks it instead, or with the version that brings it.
 * - `spec`: a spec file that imports the expectation and checks it by hand (the guided setup, the open menu).
 * - `deferred`: the artboard is not held against a page yet. The entry says until which version, where that is
 *   recorded, and why.
 *
 * `e2e/artboard-binding.spec.ts` turns red for an artboard without an entry, for an entry without an artboard, for a
 * view that is not there or runs at the wrong size, for an element that is neither on the view nor named in `omit`,
 * for a `checkedBy` whose view or spec does not expect the element,
 * for an `omit` that names something the view does check, and for a deferral without a version or a reference.
 */

export type Omission = {
    /**
     * The element as the expectation writes it: a heading, `role:name`, a text of a state, or `state:<name>` for a
     * state of the board the view never enters.
     */
    item: string;
} & (
    | {
          /** Where the element is checked instead; the guard looks that it is expected there. */
          checkedBy:
              | { view: string; as?: string }
              | { spec: string; as?: string };
      }
    | {
          /** Not built or not decided yet: the version that brings it. */
          until: string;
          /** Where the omission is recorded: an issue, or docs/designs/0.1.0/README.md. */
          ref: string;
      }
);

export type Binding =
    | { view: string; viewport: 'desktop' | 'phone'; omit?: Omission[] }
    | { spec: string; module: string; viewport: 'desktop' | 'phone' }
    | {
          deferred: { until: string; ref: string; reason: string };
      };

/** The version the suite belongs to: a deferral to an earlier one is a deferral that has expired. */
export const currentVersion = '0.1.0';

const README = 'docs/designs/0.1.0/README.md';
const ISSUE_285 = 'https://github.com/strausmann/tesserarr/issues/285';

const OPEN_BOARDS = 'e2e/artboard-open-boards.spec.ts';
const PLEX_SETTINGS = 'e2e/plex-settings.spec.ts';
const CATALOG_FILLED = 'e2e/catalog-filled.spec.ts';

const omitted = (items: string[], until: string, ref: string): Omission[] =>
    items.map((item) => ({ item, until, ref }));
const checkedOn = (view: string, items: string[]): Omission[] =>
    items.map((item) => ({ item, checkedBy: { view } }));
const checkedIn = (spec: string, items: string[]): Omission[] =>
    items.map((item) => ({ item, checkedBy: { spec } }));

// The rules of a share and the folder browser sit on the page of a share (/media-shares/{id}/grants), not on the list.
const SHARES_OMIT = checkedOn('Rules of a share', [
    'Freigaberegeln in „Serien“',
    'Ordner durchsuchen',
    'combobox:Für Nutzer',
    'searchbox:In ganz „Serien“ suchen',
    'Gefahrenbereich',
    'table:Freigaberegeln',
    'button:Regel entfernen',
    'searchbox:Auf dieser Ebene filtern',
    'combobox:Sortierung',
    'checkbox:Alle sichtbaren auswählen',
    'button:Weitere 50 laden',
    'link:Jetzt lesen lassen',
]);
const GENERAL_OMIT = omitted(
    ['Versionswarnungen', 'button:Je Dienst abweichend'],
    '0.2.0',
    'https://github.com/strausmann/tesserarr/issues/87',
);

export const bindings: Record<string, Binding> = {
    // "Mit Plex anmelden" appears once the operator switches Plex sign-in on.
    'Login.dc.html': {
        view: 'Login',
        viewport: 'desktop',
        omit: checkedIn(PLEX_SETTINGS, ['button:Mit Plex anmelden']),
    },
    'Login-Phone.dc.html': {
        view: 'Login (phone)',
        viewport: 'phone',
        omit: checkedIn(PLEX_SETTINGS, ['button:Mit Plex anmelden']),
    },
    // The board lists the first step; the spec gives the instance the board's name ("Medien-NAS") for the test. The
    // later steps are walked by e2e/login.spec.ts.
    'Invite-Phone.dc.html': {
        spec: OPEN_BOARDS,
        module: 'invite-phone',
        viewport: 'phone',
    },
    'Dashboard.dc.html': { view: 'Dashboard', viewport: 'desktop' },
    'Dashboard-Phone.dc.html': { view: 'Dashboard (phone)', viewport: 'phone' },
    'Menu-Phone.dc.html': {
        spec: 'e2e/app-shell.spec.ts',
        module: 'menu-phone',
        viewport: 'phone',
    },
    'Status.dc.html': { view: 'Status', viewport: 'desktop' },
    'Status-Phone.dc.html': { view: 'Status (phone)', viewport: 'phone' },
    'Connections.dc.html': { view: 'Connections', viewport: 'desktop' },
    'Connections-Phone.dc.html': {
        view: 'Connections (phone)',
        viewport: 'phone',
    },
    // The detail pages are views of e2e/support/detail-views.ts, run by e2e/connections.spec.ts: they need a
    // connection the spec makes and removes again. A Sonarr has no "Ausführungsort"; the Syncthing page has it.
    'Connection-Edit.dc.html': {
        view: 'Connection detail',
        viewport: 'desktop',
        omit: [
            {
                item: 'group:Ausführungsort',
                checkedBy: {
                    view: 'Connection detail (Syncthing)',
                    as: 'radiogroup:Ausführungsort',
                },
            },
            ...checkedOn('Connection detail (Syncthing)', [
                'radio:Zentrale',
                'radio:Über Satellit Keller',
            ]),
        ],
    },
    'Connection-Edit-Phone.dc.html': {
        view: 'Connection detail (phone)',
        viewport: 'phone',
    },
    'Connection-Edit-Syncthing.dc.html': {
        view: 'Connection detail (Syncthing)',
        viewport: 'desktop',
    },
    'Satellites.dc.html': { view: 'Satellites', viewport: 'desktop' },
    'Setup.dc.html': {
        spec: 'e2e/setup.spec.ts',
        module: 'setup',
        viewport: 'desktop',
    },
    'Setup-Phone.dc.html': {
        spec: 'e2e/setup.spec.ts',
        module: 'setup-phone',
        viewport: 'phone',
    },
    'Shares.dc.html': {
        view: 'Media shares',
        viewport: 'desktop',
        omit: [...SHARES_OMIT],
    },
    // The filled state needs a read index: e2e/catalog-filled.spec.ts reads one and checks it.
    'Catalog.dc.html': {
        view: 'Catalog',
        viewport: 'desktop',
        omit: checkedIn(CATALOG_FILLED, [
            'navigation:Springen zu Anfangsbuchstabe',
            'list:Titel',
            'button:Weitere 50 laden',
        ]),
    },
    'Catalog-Phone.dc.html': {
        view: 'Catalog (phone)',
        viewport: 'phone',
        omit: checkedIn(CATALOG_FILLED, [
            'list:Titel',
            'button:Weitere 50 laden',
        ]),
    },
    'Friend-Home.dc.html': { view: 'Friend home', viewport: 'desktop' },
    // "Katalog" is the title of the top bar on the board, the page says what it shows (README of the designs).
    'Friend-Home-Phone.dc.html': {
        view: 'Friend home (phone)',
        viewport: 'phone',
        omit: omitted(['Katalog'], '0.1.0', README),
    },
    'Users.dc.html': { view: 'Users', viewport: 'desktop' },
    'Users-Phone.dc.html': { view: 'Users (phone)', viewport: 'phone' },
    // The board's account is "Sam", the gate opens the colleague. On a wide screen the sidebar holds a link "Rollen und
    // Rechte" of its own, so that one is checked on the phone view, which holds the same sections stacked.
    'User-Detail.dc.html': {
        view: 'User detail',
        viewport: 'desktop',
        omit: [
            ...[
                'Sam',
                'Medienfreigaben, die Sam sieht',
                'combobox:Rolle von Sam',
                'textbox:E-Mail-Adresse von Sam',
                'button:Sam sperren',
            ].map((item) => ({
                item,
                checkedBy: {
                    view: 'User detail',
                    as: item.replace('Sam', 'E2E Colleague'),
                },
            })),
            {
                item: 'link:Rollen und Rechte',
                checkedBy: { view: 'User detail (phone)' },
            },
        ],
    },
    'Roles.dc.html': { view: 'Roles', viewport: 'desktop' },
    'Tokens.dc.html': { view: 'API tokens', viewport: 'desktop' },
    'Account.dc.html': { view: 'My account (operator)', viewport: 'desktop' },
    'Account-Phone.dc.html': { view: 'My account (phone)', viewport: 'phone' },
    'Settings-Auth.dc.html': {
        view: 'Sign-in settings',
        viewport: 'desktop',
    },
    'Settings-General.dc.html': {
        view: 'General settings',
        viewport: 'desktop',
        omit: [...GENERAL_OMIT],
    },
    'Settings-General-Phone.dc.html': {
        view: 'General settings (phone)',
        viewport: 'phone',
    },
    'Audit.dc.html': { view: 'Audit log', viewport: 'desktop' },
    'Connections-Open.dc.html': {
        view: 'Connections (open)',
        viewport: 'desktop',
    },
    // Checked at the board's own width: the status page draws the "Öffnen" column only in its table (from 1280 px, and
    // 900 to 1023 px), not in the card list. The page titles the board's "Status" and "Verbindungen" as
    // "Status und Verbindungen" and "Dienste", as Status.dc.html does.
    'Status-Open.dc.html': {
        spec: OPEN_BOARDS,
        module: 'status-open',
        viewport: 'desktop',
    },
    'Connection-Edit-External.dc.html': {
        view: 'Connection detail (external address)',
        viewport: 'desktop',
    },
    'Catalog-PlexLibrary-Open.dc.html': {
        spec: OPEN_BOARDS,
        module: 'catalog-plex-open',
        viewport: 'desktop',
    },
    'Friend-Share-OpenInPlex.dc.html': {
        view: 'Friend share (open in Plex)',
        viewport: 'desktop',
    },
    // A collage: its four "headings" name four places where a link opens something, not headings of one page. The spec
    // holds each place against the page it belongs to (connections list, detail page, friend view, catalogue).
    'Open-Links-Phone.dc.html': {
        spec: OPEN_BOARDS,
        module: 'open-links-phone',
        viewport: 'phone',
    },
    'MediaShare-FromPlex.dc.html': {
        view: 'New media share',
        viewport: 'desktop',
    },
    'MediaShare-FromPlex-Phone.dc.html': {
        view: 'New media share (phone)',
        viewport: 'phone',
    },
};

function semver(value: string): number[] | null {
    const match = /^(\d+)\.(\d+)\.(\d+)$/.exec(value);

    return match ? match.slice(1).map(Number) : null;
}

function atLeast(a: number[], b: number[]): boolean {
    for (let i = 0; i < 3; i++) {
        if (a[i] !== b[i]) {
            return a[i] > b[i];
        }
    }

    return true;
}

type CheckedView = Pick<
    GatedView,
    'name' | 'artboard' | 'viewport' | 'expect' | 'inState'
>;

/** One thing an artboard shows: in every state (`state` null), in one state only, or a state of its own. */
export type BoardElement = {
    item: string;
    state: ArtboardState | null;
    kind: 'element' | 'text' | 'state';
};

/**
 * Everything the board shows: its headings and controls, what only some states show, and a `state:<name>` for each
 * state that shows nothing of its own (nothing else would miss it when no view enters it).
 */
export function elementsOf(spec: ArtboardSpec): BoardElement[] {
    const always = [...spec.expect.headings, ...spec.expect.controls];
    const elements: BoardElement[] = always.map((item) => ({
        item,
        state: null,
        kind: 'element',
    }));
    for (const state of spec.expect.states) {
        const only = spec.inState?.[state];
        const own = [...(only?.headings ?? []), ...(only?.controls ?? [])];
        const texts = only?.texts ?? [];
        if (own.length + texts.length === 0) {
            elements.push({ item: `state:${state}`, state, kind: 'state' });
        }
        elements.push(
            ...own.map((item) => ({
                item,
                state,
                kind: 'element' as const,
            })),
            ...texts.map((item) => ({ item, state, kind: 'text' as const })),
        );
    }

    return elements;
}

/** Whether a run of the view expects the element, under the name the page gives it. */
function expects(
    board: ArtboardSpec,
    view: CheckedView,
    element: BoardElement,
    name: string,
): boolean {
    const states = view.expect.states;
    if (element.kind === 'state') {
        return states.includes(element.state!);
    }
    const inState = (state: ArtboardState) => {
        const only = view.inState?.[state];

        return (
            element.kind === 'text'
                ? (only?.texts ?? [])
                : [...(only?.headings ?? []), ...(only?.controls ?? [])]
        ).includes(name);
    };
    if (
        element.kind === 'element' &&
        [...view.expect.headings, ...view.expect.controls].includes(name)
    ) {
        return true;
    }
    if (element.state !== null) {
        return states.includes(element.state) && inState(element.state);
    }

    // What the board shows in all its states: every state of the view that the board draws has it.
    const drawn = states.filter((s) => board.expect.states.includes(s));

    return drawn.length > 0 && drawn.every(inState);
}

/**
 * Whether a spec file checks the element: it names it in a string, or it imports the expectation of the board and
 * holds the page against that state of it. A guard over source text: a comment that quotes the name would pass it.
 */
function specChecks(
    source: string,
    module: string,
    element: BoardElement,
    name: string,
): boolean {
    const label = name.slice(name.indexOf(':') + 1);

    return (
        source.includes(`'${label}'`) ||
        (element.state !== null &&
            source.includes(`artboards/${module}'`) &&
            source.includes(`inState!.${element.state}`))
    );
}

function comparisonProblems(
    artboard: ArtboardSpec,
    binding: Extract<Binding, { view: string }>,
    view: CheckedView,
    views: CheckedView[],
    specSources: Record<string, string>,
): string[] {
    const problems: string[] = [];
    const where = artboard.artboard;
    const elements = elementsOf(artboard);
    const omitted = new Map((binding.omit ?? []).map((o) => [o.item, o]));
    const pageName = (item: string) => artboard.pageNames?.[item] ?? item;

    for (const element of elements) {
        const onView = expects(artboard, view, element, pageName(element.item));
        const omission = omitted.get(element.item);
        if (!omission) {
            if (!onView) {
                problems.push(
                    `${where}: "${element.item}" is neither checked on the view "${view.name}" nor named in omit`,
                );
            }
            continue;
        }
        if (onView) {
            problems.push(
                `${where}: "${element.item}" is omitted but the view checks it: drop the omission`,
            );
        }
        if (!('checkedBy' in omission)) {
            continue;
        }
        const by = omission.checkedBy;
        const name = by.as ?? pageName(element.item);
        if ('view' in by) {
            const other = views.find((v) => v.name === by.view);
            if (!other) {
                problems.push(
                    `${where}: "${element.item}" is said to be checked on "${by.view}", which is not in gatedViews`,
                );
            } else if (!expects(artboard, other, element, name)) {
                problems.push(
                    `${where}: "${element.item}" is said to be checked on the view "${by.view}", which does not expect "${name}"`,
                );
            }
        } else {
            const source = specSources[by.spec];
            if (source === undefined) {
                problems.push(
                    `${where}: "${element.item}" is said to be checked in ${by.spec}, which is not there`,
                );
            } else if (
                !specChecks(source, artboardModule(where), element, name)
            ) {
                problems.push(
                    `${where}: "${element.item}" is said to be checked in ${by.spec}, which does not check "${name}"`,
                );
            }
        }
    }

    for (const omission of omitted.values()) {
        if (!elements.some((element) => element.item === omission.item)) {
            problems.push(
                `${where}: omit names "${omission.item}", which the artboard does not expect`,
            );
        }
        if ('checkedBy' in omission) {
            continue;
        }
        if (!semver(omission.until)) {
            problems.push(
                `${where}: omit "${omission.item}" has no version (x.y.z) in until`,
            );
        }
        if (omission.ref.trim() === '') {
            problems.push(`${where}: omit "${omission.item}" has no reference`);
        } else if (
            omission.ref !== README &&
            !/^https:\/\/github\.com\/.+\/issues\/\d+$/.test(omission.ref)
        ) {
            problems.push(
                `${where}: omit "${omission.item}" refers to "${omission.ref}": name an issue or ${README}, or say where it is checked (checkedBy)`,
            );
        }
    }

    return problems;
}

/**
 * What is wrong with the bindings: an empty list means every artboard is held against a page, or deferred with a
 * version and a reference. Pure, so that its own tests can hand it a table with a flaw.
 */
export function bindingProblems(
    table: Record<string, Binding>,
    artboards: ArtboardSpec[],
    views: CheckedView[],
    specSources: Record<string, string> = {},
): string[] {
    const problems: string[] = [];
    const names = artboards.map((a) => a.artboard);

    for (const name of names) {
        if (!(name in table)) {
            problems.push(
                `${name} has no entry in e2e/support/bindings.ts: bind it to a view, or defer it with a version and a reference`,
            );
        }
    }
    for (const name of Object.keys(table)) {
        if (!names.includes(name)) {
            problems.push(`${name} has an entry but is no artboard`);
        }
    }

    const current = semver(currentVersion)!;
    for (const artboard of artboards) {
        const binding = table[artboard.artboard];
        if (!binding) {
            continue;
        }
        const where = artboard.artboard;
        if ('deferred' in binding) {
            const { until, ref, reason } = binding.deferred;
            const version = semver(until);
            if (!version) {
                problems.push(
                    `${where}: deferred until "${until}" is no version (x.y.z)`,
                );
            } else if (!atLeast(version, current)) {
                problems.push(
                    `${where}: deferred until ${until}, which is before ${currentVersion}: the deferral has expired`,
                );
            }
            if (ref.trim() === '') {
                problems.push(
                    `${where}: a deferral names where it is recorded (ref)`,
                );
            }
            if (reason.trim() === '') {
                problems.push(`${where}: a deferral says why (reason)`);
            }
            continue;
        }
        if (binding.viewport !== artboard.viewport) {
            problems.push(
                `${where} is drawn for ${artboard.viewport} but bound at ${binding.viewport}`,
            );
        }
        if ('spec' in binding) {
            const source = specSources[binding.spec];
            if (source === undefined) {
                problems.push(
                    `${where}: the spec file ${binding.spec} is not there`,
                );
            } else if (!source.includes(`artboards/${binding.module}'`)) {
                problems.push(
                    `${where}: ${binding.spec} does not import the expectation of the artboard`,
                );
            }
            continue;
        }
        const view = views.find((v) => v.name === binding.view);
        if (!view) {
            problems.push(
                `${where}: the view "${binding.view}" is not in gatedViews`,
            );
            continue;
        }
        if (view.artboard !== artboard.artboard) {
            problems.push(
                `${where}: the view "${view.name}" follows ${view.artboard}, not this artboard`,
            );
        }
        if (view.viewport !== undefined && view.viewport !== binding.viewport) {
            problems.push(
                `${where}: bound at ${binding.viewport}, but the view "${view.name}" runs at ${view.viewport}`,
            );
        }
        if (artboard.viewport === 'phone' && view.viewport !== 'phone') {
            problems.push(
                `${where} is a phone artboard: the view "${view.name}" must say viewport: 'phone' so that it runs at 390 × 844 with touch`,
            );
        }
        problems.push(
            ...comparisonProblems(artboard, binding, view, views, specSources),
        );
    }

    return problems;
}

/** `Catalog-Phone.dc.html` → `catalog-phone`: the file of the expectation. */
export function artboardModule(artboard: string): string {
    return artboard.replace(/\.dc\.html$/, '').toLowerCase();
}

export { README, ISSUE_285 };
