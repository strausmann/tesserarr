// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ArtboardSpec } from './artboards/spec';
import type { GatedView } from './views';

/**
 * Where the expectation of every artboard is checked against a real page (issue #285). An expectation that no page
 * is held against is a promise nobody checks, so every artboard has exactly one entry here:
 *
 * - `view`: the name of a view of `gatedViews`. The view takes the artboard's headings and controls (or names the ones
 *   it leaves out in `omit`) and runs at the artboard's own size: a phone artboard at 390 × 844 with touch.
 * - `spec`: a spec file that imports the expectation and checks it by hand (the guided setup, the open menu).
 * - `deferred`: the artboard is not held against a page yet. The entry says until which version, where that is
 *   recorded, and why.
 *
 * `e2e/artboard-binding.spec.ts` turns red for an artboard without an entry, for an entry without an artboard, for a
 * view that is not there or runs at the wrong size, for an element that is neither on the view nor named in `omit`,
 * for an `omit` that names something the view does check, and for a deferral without a version or a reference.
 */
export type Omission = {
    /** The element as the expectation writes it (a heading text or `role:name`). */
    item: string;
    /** The version that brings it. */
    until: string;
    /** Where the omission is recorded (an issue, a section of docs/designs/0.1.0/README.md). */
    ref: string;
};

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
const PLEX_SETTINGS =
    'e2e/plex-settings.spec.ts (the button appears once the operator switches Plex sign-in on)';
const NOT_YET = (reason: string, ref = ISSUE_285): Binding => ({
    deferred: { until: '0.1.0', ref, reason },
});
const ISSUE_284 = 'https://github.com/strausmann/tesserarr/issues/284';

const omitted = (items: string[], until: string, ref: string): Omission[] =>
    items.map((item) => ({ item, until, ref }));

// The rules of a share and the folder browser sit on the page of a share (/media-shares/{id}/grants), not on the list.
const SHARES_OMIT = [
    ...omitted(
        [
            'Freigaberegeln in „Serien“',
            'Ordner durchsuchen',
            'combobox:Für Nutzer',
            'searchbox:In ganz „Serien“ suchen',
        ],
        '0.1.0',
        'e2e/support/views.ts, view "Rules of a share" (the page of a share holds them)',
    ),
    ...omitted(
        ['button:Medienfreigabe anlegen'],
        '0.1.0',
        'e2e/support/views.ts, view "Media shares" (it is a link to /media-shares/new since task 22b)',
    ),
];
// The list and the search of the friend view appear with shares; the name of the operator is not on the page.
const FRIEND_OMIT = omitted(
    [
        'Was Alex mit dir teilt',
        'searchbox:In den Freigaben suchen',
        'radio:Liste',
        'radio:Kacheln',
    ],
    '0.1.0',
    'e2e/support/views.ts, view "Friend home" (the heading names no operator; the filled state is in resources/js and tests/Feature)',
);
const AUTH_OMIT = omitted(
    ['Anmeldewege', 'Konten und Einladungen'],
    '0.1.0',
    ISSUE_284,
);
const GENERAL_OMIT = omitted(
    ['Versionswarnungen', 'button:Je Dienst abweichend'],
    '0.2.0',
    'https://github.com/strausmann/tesserarr/issues/87',
);

export const bindings: Record<string, Binding> = {
    'Login.dc.html': {
        view: 'Login',
        viewport: 'desktop',
        omit: [
            {
                item: 'button:Mit Plex anmelden',
                until: '0.1.0',
                ref: PLEX_SETTINGS,
            },
        ],
    },
    'Login-Phone.dc.html': {
        view: 'Login (phone)',
        viewport: 'phone',
        omit: omitted(['button:Mit Plex anmelden'], '0.1.0', PLEX_SETTINGS),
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
    'Connection-Edit.dc.html': NOT_YET(
        'the detail page is checked in e2e/connections.spec.ts with its own copy of the expectation',
        ISSUE_284,
    ),
    'Connection-Edit-Phone.dc.html': NOT_YET(
        'e2e/connections.spec.ts checks the detail page with its own copy of the expectation',
        ISSUE_284,
    ),
    'Connection-Edit-Syncthing.dc.html': NOT_YET(
        '"Ordner auf dieser Instanz" and the switch "Nur mit Problemen" are not built',
        ISSUE_284,
    ),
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
    'Catalog.dc.html': { view: 'Catalog', viewport: 'desktop' },
    'Catalog-Phone.dc.html': { view: 'Catalog (phone)', viewport: 'phone' },
    'Friend-Home.dc.html': {
        view: 'Friend home',
        viewport: 'desktop',
        omit: [...FRIEND_OMIT],
    },
    'Friend-Home-Phone.dc.html': {
        view: 'Friend home (phone)',
        viewport: 'phone',
        omit: [
            ...FRIEND_OMIT.filter((o) => !o.item.startsWith('radio:')),
            ...omitted(
                ['Katalog'],
                '0.1.0',
                'e2e/support/views.ts, view "Friend home (phone)" (Katalog is the title of the top bar, not a heading of the page)',
            ),
        ],
    },
    'Users.dc.html': { view: 'Users', viewport: 'desktop' },
    'Users-Phone.dc.html': { view: 'Users (phone)', viewport: 'phone' },
    'User-Detail.dc.html': NOT_YET(
        'role, shares, log filter and danger zone are not built',
        ISSUE_284,
    ),
    'Roles.dc.html': { view: 'Roles', viewport: 'desktop' },
    'Tokens.dc.html': { view: 'API tokens', viewport: 'desktop' },
    'Account.dc.html': { view: 'My account (operator)', viewport: 'desktop' },
    'Account-Phone.dc.html': { view: 'My account (phone)', viewport: 'phone' },
    'Settings-Auth.dc.html': {
        view: 'Sign-in settings',
        viewport: 'desktop',
        omit: [...AUTH_OMIT],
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
    'Connection-Edit-External.dc.html': NOT_YET(
        'the heading "Wer sieht den Link?" is not built',
        ISSUE_284,
    ),
    'Catalog-PlexLibrary-Open.dc.html': {
        spec: OPEN_BOARDS,
        module: 'catalog-plex-open',
        viewport: 'desktop',
    },
    'Friend-Share-OpenInPlex.dc.html': NOT_YET(
        'it contradicts Friend-Home.dc.html: two artboards, one page',
    ),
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

/** The elements of an expectation, in the spelling of the omissions. */
export function elementsOf(spec: Pick<ArtboardSpec, 'expect'>): string[] {
    return [...spec.expect.headings, ...spec.expect.controls];
}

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

/**
 * What is wrong with the bindings: an empty list means every artboard is held against a page, or deferred with a
 * version and a reference. Pure, so that its own tests can hand it a table with a flaw.
 */
export function bindingProblems(
    table: Record<string, Binding>,
    artboards: ArtboardSpec[],
    views: Pick<GatedView, 'name' | 'artboard' | 'viewport' | 'expect'>[],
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
        const have = new Set([
            ...view.expect.headings,
            ...view.expect.controls,
        ]);
        const omitted = new Map((binding.omit ?? []).map((o) => [o.item, o]));
        for (const item of elementsOf(artboard)) {
            if (!have.has(item) && !omitted.has(item)) {
                problems.push(
                    `${where}: "${item}" is neither checked on the view "${view.name}" nor named in omit with a version and a reference`,
                );
            }
        }
        for (const omission of omitted.values()) {
            if (!elementsOf(artboard).includes(omission.item)) {
                problems.push(
                    `${where}: omit names "${omission.item}", which the artboard does not expect`,
                );
            }
            if (have.has(omission.item)) {
                problems.push(
                    `${where}: "${omission.item}" is omitted but the view checks it: drop the omission`,
                );
            }
            if (!semver(omission.until)) {
                problems.push(
                    `${where}: omit "${omission.item}" has no version (x.y.z) in until`,
                );
            }
            if (omission.ref.trim() === '') {
                problems.push(
                    `${where}: omit "${omission.item}" has no reference`,
                );
            }
        }
    }

    return problems;
}

/** `Catalog-Phone.dc.html` → `catalog-phone`: the file of the expectation. */
export function artboardModule(artboard: string): string {
    return artboard.replace(/\.dc\.html$/, '').toLowerCase();
}

export { README, ISSUE_285 };
