// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Every view of the interface that the UI gate checks (ADR-0006). A task that
 * builds or changes a view adds it here together with its artboard: the name
 * of the artboard in the mockup canvas and what that artboard shows.
 */

import { account } from './artboards/account';
import { accountPhone } from './artboards/account-phone';
import { connectionsOpen } from './artboards/connections-open';
import { mediaShareFromPlexPhone } from './artboards/media-share-from-plex-phone';
import { connections } from './artboards/connections';
import { connectionsPhone } from './artboards/connections-phone';
import { usersPhone } from './artboards/users-phone';
import { friendHomePhone } from './artboards/friend-home-phone';
import { loginPhone } from './artboards/login-phone';
import { settingsGeneralPhone } from './artboards/settings-general-phone';
import { audit } from './artboards/audit';
import { catalog } from './artboards/catalog';
import { catalogPhone } from './artboards/catalog-phone';
import { dashboard } from './artboards/dashboard';
import { dashboardPhone } from './artboards/dashboard-phone';
import { friendHome } from './artboards/friend-home';
import type { Page } from '@playwright/test';
import {
    ensureOwnRole,
    openColleagueAccount,
    openPasswordForm,
    openShareRules,
    seedStartPage,
} from './artboard';
import { asPage } from './artboards/spec';
import type { ArtboardSpec } from './artboards/spec';
import {
    showFriendShares,
    showOpenConnections,
    showPlexProposals,
    showShareRules,
} from './board-data';
import { friendShareOpen } from './artboards/friend-share-open';
import { mediaShareFromPlex } from './artboards/media-share-from-plex';
import { userDetail } from './artboards/user-detail';
import { status } from './artboards/status';
import { statusPhone } from './artboards/status-phone';
import { login } from './artboards/login';
import { roles } from './artboards/roles';
import { settingsAuth } from './artboards/settings-auth';
import { satellites } from './artboards/satellites';
import { shares } from './artboards/shares';
import { settingsGeneral } from './artboards/settings-general';
import { tokens } from './artboards/tokens';
import { users } from './artboards/users';

export type Role = 'guest' | 'friend' | 'operator' | 'colleague' | 'recovered';

/** What the cards of an empty start page say (health, invitations, log). */
export const emptyStartPage = [
    'Noch nichts zu überwachen',
    'Keine offenen Einladungen',
    'Noch nichts im Protokoll',
];

export type ArtboardState = 'empty' | 'error' | 'loading' | 'filled';

/**
 * What an artboard shows, found by role and accessible name (`getByRole`), not
 * by pixels. A control is written `role:name`, for example `button:Log in` or
 * `password:Password` (a password field has no ARIA role, so `password:` or `masked:` find
 * it by its label). Each state needs a fixture in `stateFixtures`
 * (e2e/support/artboard.ts) that puts the view into it.
 */
export type ArtboardExpectation = {
    headings: string[];
    controls: string[];
    states: ArtboardState[];
};

/**
 * What only some states of an artboard show (the list when there is content,
 * the hint when there is none), keyed by state. `assertArtboardStates` checks
 * these in their state only; `ArtboardExpectation` holds what every state
 * shows. A key must be one of the view's `states`.
 */
export type ArtboardStateElements = Partial<
    Record<
        ArtboardState,
        { headings?: string[]; controls?: string[]; texts?: string[] }
    >
>;

export type GatedView = {
    name: string;
    path: string;
    as: Role;
    artboard: string;
    expect: ArtboardExpectation;
    inState?: ArtboardStateElements;
    /**
     * The browser language of the check (Accept-Language). The artboards are
     * German, so a view checked against their labels runs in `de-DE`.
     */
    locale?: string;
    /** Opens what the artboard shows open but the page folds (task 11: the password form on a phone). */
    prepare?: (page: Page) => Promise<void>;
    /**
     * Which artboard family the view follows. A page that draws a table on a wide screen and a list on a phone has
     * two artboards with different controls; each is checked at its own widths. Without it the view is checked at
     * every width, as before.
     */
    viewport?: 'desktop' | 'phone';
};

// The start page and the status page (task P12) show real data: `seedStartPage` makes a satellite, a connection
// and an invitation before the view is checked, so every part of the artboard is there.
export const gatedViews: GatedView[] = [
    // Task 11: the sign-in (Login.dc.html) without "Mit Plex anmelden": Plex
    // is off until the operator switches it on (task 14), and a fresh
    // instance has it off; e2e/plex-settings.spec.ts checks that the button
    // appears once it is on. The page adds "Angemeldet bleiben", which the
    // artboard lacks (see PR).
    {
        name: 'Login',
        path: '/login',
        as: 'guest',
        artboard: login.artboard,
        locale: 'de-DE',
        prepare: openPasswordForm,
        expect: {
            headings: login.expect.headings,
            controls: [
                ...without(login.expect.controls, ['button:Mit Plex anmelden']),
                'checkbox:Angemeldet bleiben',
            ],
            states: ['empty', 'error'],
        },
    },
    {
        name: 'Dashboard',
        path: '/dashboard',
        as: 'operator',
        artboard: dashboard.artboard,
        locale: 'de-DE',
        viewport: 'desktop',
        prepare: seedStartPage,
        // The whole artboard. Left out on purpose, with the version that brings it (docs/designs/0.1.0/README.md):
        // "Braucht Aufmerksamkeit", the banner "N Dienste veraltet" (0.2.0) and "Verknüpfte Instanzen" (0.4.0).
        // The link to the status page sits in the health card only when there is something to watch; the empty start
        // page (the artboard draws none) says so in each card.
        expect: {
            ...dashboard.expect,
            controls: without(dashboard.expect.controls, [
                'link:Zur Statusseite',
            ]),
            states: ['filled', 'empty'],
        },
        inState: {
            filled: { controls: ['link:Zur Statusseite'] },
            empty: { texts: emptyStartPage },
        },
    },
    {
        name: 'Dashboard (phone)',
        path: '/dashboard',
        as: 'operator',
        artboard: dashboardPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        prepare: seedStartPage,
        expect: {
            ...dashboardPhone.expect,
            controls: without(dashboardPhone.expect.controls, [
                'link:Alle Details auf der Statusseite',
            ]),
            states: ['filled', 'empty'],
        },
        inState: {
            filled: { controls: ['link:Alle Details auf der Statusseite'] },
            empty: { texts: emptyStartPage },
        },
    },
    // Friend-Share-OpenInPlex.dc.html: the link that opens a share in Plex, under the headings of the friend's start
    // page (the board's own wording is out of date, README of the designs).
    {
        name: 'Friend share (open in Plex)',
        path: '/shared',
        as: 'friend',
        artboard: friendShareOpen.artboard,
        locale: 'de-DE',
        prepare: showFriendShares,
        expect: {
            headings: asPage(friendShareOpen, friendShareOpen.expect.headings),
            controls: asPage(friendShareOpen, friendShareOpen.expect.controls),
            states: ['filled'],
        },
    },
    {
        name: 'Friend home',
        path: '/shared',
        as: 'friend',
        artboard: friendHome.artboard,
        locale: 'de-DE',
        // The artboard names the operator ('Was Alex mit dir teilt'); the title stays general (pageNames). A fresh
        // instance has no share: the search, the list and the switch of "Deine Freigaben" are checked in the filled
        // state, with a share handed to the page. "Meine Token" shows its empty state (task 9).
        expect: {
            headings: asPage(friendHome, friendHome.expect.headings),
            controls: ['link:Konto verwalten'],
            states: ['empty', 'filled'],
        },
        inState: {
            empty: {
                texts: ['Noch nichts mit dir geteilt', 'Noch keine Token'],
            },
            filled: {
                controls: without(friendHome.expect.controls, [
                    'link:Konto verwalten',
                ]),
            },
        },
    },
    // Task 8, with the open invitations of task 10 (filled: one invitation;
    // empty: none, with its empty state).
    {
        name: 'Users',
        path: '/users',
        as: 'operator',
        artboard: users.artboard,
        locale: 'de-DE',
        expect: users.expect,
        inState: users.inState,
    },
    // The account of a person (issue #284), opened from the list (a detail page has an id): the artboard's "Sam" is
    // the e2e colleague. Left out on purpose, with the version that brings it (docs/designs/0.1.0/README.md):
    // "Gruppen", the connection ways, the linked instance, the Syncthing devices and the transfer history. On a wide
    // screen the sidebar holds a link "Rollen und Rechte" of its own, so that one is checked on the phone only.
    {
        name: 'User detail',
        path: '/users',
        as: 'operator',
        artboard: userDetail.artboard,
        locale: 'de-DE',
        viewport: 'desktop',
        prepare: openColleagueAccount,
        expect: {
            headings: ofColleague(userDetail.expect.headings),
            controls: ofColleague(
                without(userDetail.expect.controls, ['link:Rollen und Rechte']),
            ),
            states: ['filled'],
        },
    },
    // No phone artboard: the same sections stacked, the danger zone last.
    {
        name: 'User detail (phone)',
        path: '/users',
        as: 'operator',
        artboard: userDetail.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        prepare: openColleagueAccount,
        expect: {
            headings: ofColleague(userDetail.expect.headings),
            controls: ofColleague(userDetail.expect.controls),
            states: ['filled'],
        },
    },
    {
        name: 'Roles',
        path: '/roles',
        as: 'operator',
        artboard: roles.artboard,
        locale: 'de-DE',
        // The board shows an own role: the view makes it, whatever ran before.
        prepare: ensureOwnRole,
        expect: roles.expect,
    },
    // Task 8b. Without the sections of later tasks: "Versionswarnungen" and
    // its "Je Dienst abweichend" (version checks, 16c/16d) and the fields
    // marked "ab 0.2.0" or "Vorschau 0.2.0". The page adds "Sicherungen vor
    // einer Migration behalten", which the artboard lacks: a deliberate
    // addition (`additions` of the spec, docs/designs/0.1.0/README.md), checked
    // in `inState`.
    {
        name: 'General settings',
        path: '/settings/general',
        as: 'operator',
        artboard: settingsGeneral.artboard,
        locale: 'de-DE',
        expect: {
            headings: without(settingsGeneral.expect.headings, [
                'Versionswarnungen',
            ]),
            controls: without(settingsGeneral.expect.controls, [
                'button:Je Dienst abweichend',
            ]),
            states: ['filled'],
        },
        inState: {
            filled: { controls: settingsGeneral.additions ?? [] },
        },
    },
    // Task 8a. My account as the frame page: the address, the sign-in methods
    // and the language. Task 11 brings the passkeys in ("Passkeys", "Passkey
    // hinzufügen"), task 12 the authenticator app and the recovery codes. A
    // friend without an app sees "Authenticator-App einrichten" in place of
    // "Neu einrichten" and "Entfernen", which the operator's view checks.
    {
        name: 'My account',
        path: '/account',
        as: 'friend',
        artboard: account.artboard,
        locale: 'de-DE',
        expect: {
            headings: account.expect.headings,
            controls: without(account.expect.controls, [
                'button:Neu einrichten',
                'button:Entfernen',
            ]),
            states: ['empty'],
        },
    },
    // Task 12. The operator of the artboard: an authenticator app and a set
    // of recovery codes (the e2e operator gets both, App\Testing\E2eLoginController).
    {
        name: 'My account (operator)',
        path: '/account',
        as: 'operator',
        artboard: account.artboard,
        locale: 'de-DE',
        expect: account.expect,
    },
    // Task 12 builds the part "Zweiter Faktor" of the sign-in settings, task
    // 13 the OIDC providers (without a provider the form shows "Neuer
    // Anbieter"), P14 "Anmeldewege" and "Konten und Einladungen": the whole artboard.
    {
        name: 'Sign-in settings',
        path: '/settings/sign-in',
        as: 'operator',
        artboard: settingsAuth.artboard,
        locale: 'de-DE',
        expect: settingsAuth.expect,
    },
    // Task 9. The operator sees every token. There is no preset "Satellit":
    // a satellite gets its token with its registration code (task 18).
    {
        name: 'API tokens',
        path: '/tokens',
        as: 'operator',
        artboard: tokens.artboard,
        locale: 'de-DE',
        // The artboard's danger zone belongs to a token's detail, which opens with the first token: the check needs
        // one, whichever test of the (parallel) file runs first.
        prepare: async (page) => {
            const danger = page.getByRole('heading', {
                name: 'Gefahrenbereich',
                exact: true,
            });
            if ((await danger.count()) === 0) {
                await page
                    .getByRole('textbox', { name: 'Name' })
                    .fill('Katalog-Export');
                await page
                    .getByRole('radio', { name: 'Arr-Anbindung' })
                    .check();
                await page
                    .getByRole('button', { name: 'Token erzeugen' })
                    .click();
                await page
                    .getByRole('heading', { name: '„Katalog-Export“ erzeugt' })
                    .waitFor();
                await page.goto('/tokens', { waitUntil: 'networkidle' });
            }
        },
        expect: tokens.expect,
    },
    // Task 17: the media shares. The rules and the folder browser of the board are on the page of a share (view "Rules
    // of a share"). "Medienfreigabe anlegen" is a link to /media-shares/new since task 22b.
    {
        name: 'Media shares',
        path: '/media-shares',
        as: 'operator',
        artboard: shares.artboard,
        locale: 'de-DE',
        expect: {
            headings: shares.expect.headings.slice(0, 1),
            controls: asPage(shares, ['button:Medienfreigabe anlegen']),
            states: ['filled'],
        },
    },
    // The page that makes a share, with the proposals of the two Plex servers of the board.
    {
        name: 'New media share',
        path: '/media-shares/new',
        as: 'operator',
        artboard: mediaShareFromPlex.artboard,
        locale: 'de-DE',
        viewport: 'desktop',
        prepare: showPlexProposals,
        expect: boardExpect(mediaShareFromPlex),
    },
    // The rules of a share (Shares.dc.html), of the share "Serien" (made first, as the view "Media shares" does).
    {
        name: 'Rules of a share',
        path: '/media-shares',
        as: 'operator',
        artboard: '(part of Shares.dc.html)',
        locale: 'de-DE',
        prepare: async (page) => {
            await openShareRules(page);
            await showShareRules(page, 'filled');
        },
        expect: {
            headings: asPage(shares, shares.expect.headings.slice(1)),
            controls: asPage(
                shares,
                without(shares.expect.controls, [
                    'button:Medienfreigabe anlegen',
                ]),
            ),
            states: shares.expect.states,
        },
        inState: {
            filled: {
                headings: asPage(shares, shares.inState!.filled!.headings!),
                controls: asPage(shares, shares.inState!.filled!.controls!),
            },
            empty: {
                controls: asPage(shares, shares.inState!.empty!.controls!),
            },
        },
    },
    // Task 21: the catalogue. A fresh instance has no share, so the view is checked in its empty state; the
    // filled state (the jump bar, the list of titles, "Weitere 50 laden") needs a read index:
    // e2e/catalog-filled.spec.ts reads one and checks it.
    {
        name: 'Catalog',
        path: '/catalog',
        as: 'operator',
        artboard: catalog.artboard,
        locale: 'de-DE',
        expect: {
            headings: catalog.expect.headings,
            controls: catalog.expect.controls,
            states: ['empty'],
        },
        viewport: 'desktop',
        inState: { empty: catalog.inState!.empty },
    },
    // The phone of the catalogue (Catalog-Phone.dc.html): the magnifier "Suche öffnen" of the top bar replaces the
    // search field of the page (#285). Checked at 390 px with touch, in the empty state as the desktop view is.
    {
        name: 'Catalog (phone)',
        path: '/catalog',
        as: 'operator',
        artboard: catalogPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        expect: {
            headings: catalogPhone.expect.headings,
            controls: catalogPhone.expect.controls,
            states: ['empty'],
        },
        inState: { empty: catalogPhone.inState!.empty },
    },
    // Task 18: the satellites. The artboard's detail is the one of "Altes NAS"
    // (the fixture registers it and opens it); the one-time token panel is the
    // artboard's top section, shown after a registration.
    {
        name: 'Satellites',
        path: '/satellites',
        as: 'operator',
        artboard: satellites.artboard,
        locale: 'de-DE',
        expect: satellites.expect,
    },
    // Task 19: the connections. The artboard's "Ausführungsort" is Syncthing's only (the detail page of a Sonarr
    // has none, the brief allows a satellite for Syncthing only), and the part "Instanz im Überblick" of
    // Syncthing comes with 0.2.0. The views of the detail pages are in e2e/support/detail-views.ts;
    // e2e/connections.spec.ts makes their connections and runs the gate on them.
    {
        name: 'Connections',
        path: '/connections',
        as: 'operator',
        artboard: connections.artboard,
        locale: 'de-DE',
        expect: boardExpect(connections),
    },
    {
        name: 'New connection',
        path: '/admin/connections/new/sonarr',
        as: 'operator',
        artboard: 'Connection-Edit.dc.html',
        locale: 'de-DE',
        expect: {
            headings: ['Neue Sonarr-Verbindung'],
            controls: [
                'textbox:Anzeigename',
                'textbox:Kürzel',
                'textbox:Adresse',
                'masked:API-Schlüssel',
                'button:Verbindung anlegen',
                'link:Abbrechen',
            ],
            states: [],
        },
    },
    // Task P12: the status page (Status.dc.html, Status-Phone.dc.html) with satellites, services and "Test all". The
    // backups before migrations (task 19) are an addition of the page that the artboard does not show.
    {
        name: 'Status',
        path: '/status',
        as: 'operator',
        artboard: status.artboard,
        locale: 'de-DE',
        viewport: 'desktop',
        prepare: seedStartPage,
        expect: status.expect,
    },
    {
        name: 'Status (phone)',
        path: '/status',
        as: 'operator',
        artboard: statusPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        prepare: seedStartPage,
        // The whole artboard, with the magnifier "Suche öffnen" of the app bar (#285).
        expect: statusPhone.expect,
    },
    // Task 23: the self-test (the self-test part of Status.dc.html). The state of the checks depends on what runs
    // next to the instance, so the artboard lists the structure, not a state.
    {
        name: 'Self-test',
        path: '/admin/selftest',
        as: 'operator',
        artboard: 'Status.dc.html',
        locale: 'de-DE',
        expect: {
            headings: ['Selbsttest', 'Ergebnis', 'Prüfungen'],
            controls: ['button:Erneut prüfen', 'link:Zurück zur Statusseite'],
            states: [],
        },
    },
    {
        name: 'Audit log',
        path: '/audit',
        as: 'operator',
        artboard: audit.artboard,
        locale: 'de-DE',
        expect: audit.expect,
    },
    // The phone artboards of the pages above (issue #285): the same pages at 390 x 844 with touch, held against the
    // expectation of the phone artboard. The state fixtures are the ones of the desktop view (stateFixtures).
    {
        name: 'Login (phone)',
        path: '/login',
        as: 'guest',
        artboard: loginPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        prepare: openPasswordForm,
        expect: {
            headings: loginPhone.expect.headings,
            controls: [
                ...without(loginPhone.expect.controls, [
                    'button:Mit Plex anmelden',
                ]),
                'checkbox:Angemeldet bleiben',
            ],
            states: loginPhone.expect.states,
        },
    },
    {
        name: 'Connections (phone)',
        path: '/connections',
        as: 'operator',
        artboard: connectionsPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        expect: connectionsPhone.expect,
    },
    {
        name: 'Friend home (phone)',
        path: '/shared',
        as: 'friend',
        artboard: friendHomePhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        // "Katalog" is the title of the top bar on the board, not a heading of the page.
        expect: {
            headings: asPage(
                friendHomePhone,
                without(friendHomePhone.expect.headings, ['Katalog']),
            ),
            controls: ['link:Konto verwalten'],
            states: ['empty', 'filled'],
        },
        inState: {
            filled: { controls: friendHomePhone.expect.controls },
        },
    },
    {
        name: 'My account (phone)',
        path: '/account',
        as: 'operator',
        artboard: accountPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        expect: accountPhone.expect,
    },
    {
        name: 'General settings (phone)',
        path: '/settings/general',
        as: 'operator',
        artboard: settingsGeneralPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        expect: {
            headings: without(settingsGeneralPhone.expect.headings, [
                'Versionswarnungen',
            ]),
            controls: without(settingsGeneralPhone.expect.controls, [
                'button:Je Dienst abweichend',
            ]),
            states: ['filled'],
        },
    },
    // The boards with the open links (issue #285): the same pages, held against the headings of their boards.
    {
        name: 'Connections (open)',
        path: '/connections',
        as: 'operator',
        artboard: connectionsOpen.artboard,
        locale: 'de-DE',
        viewport: 'desktop',
        prepare: showOpenConnections,
        expect: boardExpect(connectionsOpen),
    },
    {
        name: 'New media share (phone)',
        path: '/media-shares/new',
        as: 'operator',
        artboard: mediaShareFromPlexPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        prepare: showPlexProposals,
        expect: boardExpect(mediaShareFromPlexPhone),
    },
    {
        name: 'Users (phone)',
        path: '/users',
        as: 'operator',
        artboard: usersPhone.artboard,
        locale: 'de-DE',
        viewport: 'phone',
        expect: usersPhone.expect,
        inState: usersPhone.inState,
    },
];

/** The labels of the account artboard, for the account the gate opens. */
function ofColleague(list: string[]): string[] {
    return list.map((item) => item.replace('Sam', 'E2E Colleague'));
}

/** The expectation of a board in the words of the page. */
export function boardExpect(spec: ArtboardSpec): ArtboardExpectation {
    return {
        headings: asPage(spec, spec.expect.headings),
        controls: asPage(spec, spec.expect.controls),
        states: spec.expect.states,
    };
}

export function without(list: string[], drop: string[]): string[] {
    return list.filter((item) => !drop.includes(item));
}

/**
 * The viewports of the gate: the two phone widths of issue #282 (360 and 390, with touch emulation), a tablet, a
 * desktop, plus a phone with the keyboard open.
 */
export const gateViewports = [
    { name: '360', width: 360, height: 800, touch: true },
    { name: '390', width: 390, height: 844, touch: true },
    { name: '768', width: 768, height: 1024, touch: false },
    // The widths where the table and the app frame meet: 900 is the first with a table, 1024 and 1280 are the usual
    // laptops (the review of #290 found the users and roles tables scrolling sideways exactly there).
    { name: '900', width: 900, height: 900, touch: false },
    { name: '1024', width: 1024, height: 768, touch: false },
    { name: '1280', width: 1280, height: 800, touch: false },
    { name: '1440', width: 1440, height: 900, touch: false },
    { name: '360x420 (keyboard)', width: 360, height: 420, touch: true },
] as const;

/** The widths a view of the `desktop` family is checked at (the tables) and the ones of the `phone` family (the lists). */
export function viewportsFor(view: Pick<GatedView, 'viewport'>) {
    if (view.viewport === 'desktop') {
        return gateViewports.filter((v) => v.width >= 720);
    }
    if (view.viewport === 'phone') {
        return [...gateViewports.filter((v) => v.width < 720), phoneViewport];
    }

    return gateViewports;
}

/** The phone of the artboards: 390 × 844, with touch (Dashboard-Phone.dc.html and the others). */
export const phoneViewport = {
    name: '390x844 (touch)',
    width: 390,
    height: 844,
    touch: true,
} as const;

export const themes = ['light', 'dark'] as const;
export type Theme = (typeof themes)[number];
