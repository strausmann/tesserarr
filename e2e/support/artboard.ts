// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import type {
    ArtboardExpectation,
    ArtboardState,
    ArtboardStateElements,
} from './views';
import {
    showFriendShares,
    showOpenConnections,
    showPlexProposals,
    showShareRules,
} from './board-data';
import { withPageProps } from './page-props';

/** The start page of an operator with no satellite, no connection, no invitation and no log line. */
async function showEmptyStartPage(page: Page): Promise<void> {
    await withPageProps(page, 'Dashboard', {
        health: { satellites: [], connections: [] },
        invitations: { total: 0, items: [] },
        audit: [],
    });
    await page.reload();
    await expect(page.getByText('Noch nichts zu überwachen')).toBeVisible();
}

/**
 * Puts a freshly opened view into one state of its artboard and asserts what
 * only that state shows. Keyed by the view name of `gatedViews`.
 */
export type StateFixture = (page: Page) => Promise<void>;

/**
 * On a phone the password form of the sign-in is folded behind "Mit
 * Benutzername anmelden" (Login-Phone.dc.html); the artboard shows it open.
 */
export async function openPasswordForm(page: Page): Promise<void> {
    const reveal = page.getByRole('button', {
        name: 'Mit Benutzername anmelden',
    });
    if (await reveal.isVisible()) {
        // A programmatic click: the focus (and with it the start of the
        // gate's Tab walk) stays at the top of the page.
        await reveal.evaluate((el) => (el as HTMLButtonElement).click());
    }
}

/**
 * Makes the connection "Sonarr HD" of the artboards through its form (an address that never answers). Saving tests the
 * typed values first, so the save stops with the reason; "Trotzdem speichern" stores it with that failure as its status.
 */
export async function createSonarrHd(page: Page): Promise<void> {
    const existing = await page.goto('/admin/connections/sonarr-hd');
    if (existing?.ok()) {
        return;
    }
    await page.goto('/admin/connections/new/sonarr');
    await page.getByRole('textbox', { name: 'Anzeigename' }).fill('Sonarr HD');
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill('http://sonarr.example.invalid:8989');
    await page.getByLabel('API-Schlüssel').fill('e2e-fixture-not-a-secret');
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await page
        .getByRole('button', { name: 'Trotzdem speichern' })
        .click({ timeout: 20_000 });
    await expect(
        page.getByRole('heading', { name: 'Sonarr HD', level: 1 }),
    ).toBeVisible();
}

/**
 * Makes the connection "Syncthing Keller" of the artboard through its form (an address that never answers, so the folder
 * list says that in words). The satellite Keller (a test route of the e2e image) is made first: the artboard's "Ausführungsort"
 * offers it.
 */
export async function createSyncthingKeller(page: Page): Promise<void> {
    expect(
        (await page.request.get('/_testing/satellite')).ok(),
        'the e2e image makes the satellite Keller',
    ).toBe(true);
    const existing = await page.goto('/admin/connections/syncthing-keller');
    if (existing?.ok()) {
        return;
    }
    await page.goto('/admin/connections/new/syncthing');
    await page
        .getByRole('textbox', { name: 'Anzeigename' })
        .fill('Syncthing Keller');
    await page
        .getByRole('textbox', { name: 'Adresse', exact: true })
        .fill('http://syncthing.example.invalid:8384');
    await page.getByLabel('API-Schlüssel').fill('e2e-fixture-not-a-secret');
    await page.getByRole('button', { name: 'Verbindung anlegen' }).click();
    await page
        .getByRole('button', { name: 'Trotzdem speichern' })
        .click({ timeout: 20_000 });
    await expect(
        page.getByRole('heading', { name: 'Syncthing Keller', level: 1 }),
    ).toBeVisible();
}

let invitationMade = false;

/**
 * Gives the start page and the status page something to show, as the artboards do: the satellite "Keller" that has
 * just reported (a test route of the e2e image, no token), the connection "Sonarr HD" whose address never answers (so
 * the page has a failure to name), and one open invitation. Idempotent; comes back to the page it was called on.
 */
export async function seedStartPage(page: Page): Promise<void> {
    const back = page.url();
    expect(
        (await page.request.get('/_testing/satellite')).ok(),
        'the e2e image makes the satellite Keller',
    ).toBe(true);
    if (!invitationMade) {
        expect(
            (await page.request.get('/_testing/invitation/access')).ok(),
            'the e2e image issues an invitation',
        ).toBe(true);
        invitationMade = true;
    }
    await createSonarrHd(page);
    await page.goto(back);
}

/**
 * The start page data plus an external address for "Sonarr HD" (the board "Status mit Öffnen"): the status page then
 * has a link that opens the service. Idempotent; comes back to the page it was called on.
 */
export async function seedOpenLink(page: Page): Promise<void> {
    await seedStartPage(page);
    const back = page.url();
    await page.goto('/admin/connections/sonarr-hd');
    const external = page.getByRole('textbox', {
        name: 'Externe Adresse (zum Öffnen im Browser)',
    });
    if ((await external.inputValue()) === '') {
        await external.fill('https://sonarr.example.invalid');
        await page
            .getByRole('button', { name: 'Speichern', exact: true })
            .first()
            .click();
        // The address of the service never answers, so the save may ask first.
        // Exact: "gespeichert." also ends other sentences of the page.
        const saved = page.getByText('Gespeichert.', { exact: true });
        const anyway = page.getByRole('button', { name: 'Trotzdem speichern' });
        await expect(anyway.or(saved)).toBeVisible({ timeout: 20_000 });
        if (await anyway.isVisible()) {
            await anyway.click();
            await expect(saved).toBeVisible({ timeout: 20_000 });
        }
    }
    await page.goto(back);
}

/**
 * Opens what the first matching link points to, as a fresh page. Not a click and then a reload: the clicked page starts
 * its own requests at once, and a reload while one is in flight aborts it (`net::ERR_ABORTED` in the gate).
 */
export async function openByAddress(page: Page, link: string): Promise<void> {
    // The resolved address of the anchor, not its attribute: a relative one is relative to this page.
    const address = await page
        .locator(link)
        .first()
        .evaluate((anchor) => (anchor as HTMLAnchorElement).href);
    await page.goto(address);
}

/**
 * The artboard draws the account of an instance that takes account addresses. The e2e instance does not (the setting
 * is off, and without the field the page says where to switch it on: e2e/remove-account.spec.ts), and switching it on
 * would need a mail account and change other views. So only this page is told that an address can be entered.
 */
async function allowAccountAddresses(page: Page): Promise<void> {
    // Changed in the page, after it is parsed and before its scripts run. An answer that Playwright fulfils itself
    // would not do: Chromium then blocks the page's own assets (private network access).
    await page.addInitScript(() => {
        document.addEventListener('readystatechange', () => {
            const data = document.querySelector('script[data-page]');
            if (
                /\/users\/\d+$/.test(window.location.pathname) &&
                data?.textContent
            ) {
                data.textContent = data.textContent.replace(
                    /"entry":\{"allowed":false,"reason":"[a-z_]+"\}/,
                    '"entry":{"allowed":true,"reason":null}',
                );
            }
        });
    });
}

/**
 * Opens the page of the colleague, the account with something to show that is not the operator's own (issue #284):
 * only such a page has the whole danger zone. The colleague is made by its sign-in in a context of its own, so the
 * session of the page stays the operator's.
 */
export async function openColleagueAccount(page: Page): Promise<void> {
    await allowAccountAddresses(page);
    await page.goto('/users');
    const context = await request.newContext({
        baseURL: new URL(page.url()).origin,
    });
    await context.get('/_testing/login/colleague');
    await context.dispose();
    await page.goto('/users');
    await openByAddress(
        page,
        'a[href*="/users/"]:has-text("E2E Colleague"):visible',
    );
    await expect(page).toHaveURL(/\/users\/\d+$/);
}

/**
 * Opens the rules page of a share: makes the share "Serien" first when the instance has none (the folder is one the e2e
 * image holds), then follows the link of its row, as a person does.
 */
export async function openShareRules(page: Page): Promise<void> {
    await page.goto('/media-shares');
    if ((await page.locator('a[href$="/grants"]:visible').count()) === 0) {
        await page.goto('/media-shares/new');
        // With a Plex connection (the setup tests leave one) the page opens on "Aus Plex übernehmen".
        const byHand = page.getByRole('radio', { name: 'Von Hand' });
        if ((await byHand.count()) > 0) {
            await byHand.click();
        }
        const form = page.locator('#tr-media-share-create');
        await form.getByLabel('Name der Freigabe').fill('Serien');
        await form
            .getByLabel('Ordner auf diesem Server')
            .fill('/srv/media-test/artboard');
        await form
            .getByRole('button', { name: 'Medienfreigabe anlegen' })
            .click();
        await page.waitForURL(/\/media-shares$/);
    }
    // Opened once, by its address: no notice of the share just made, and the start of the Tab order at the top.
    await openByAddress(
        page,
        'tr:has-text("Serien") a[href$="/grants"]:visible, li:has-text("Serien") a[href$="/grants"]:visible',
    );
    await expect(page).toHaveURL(/\/media-shares\/\d+\/grants$/);

    // The folders of the first level are fetched after the page is there: measured once they are in.
    await page.waitForFunction(
        () => document.querySelector('[aria-busy="true"]') === null,
    );
    await page.waitForLoadState('networkidle');
}

export const stateFixtures: Record<
    string,
    Partial<Record<ArtboardState, StateFixture>>
> = {
    // Task 11: the sign-in of Login.dc.html, checked in German.
    Login: {
        empty: async (page) => {
            await openPasswordForm(page);
            await expect(
                page.getByRole('textbox', { name: 'Benutzername oder E-Mail' }),
            ).toHaveValue('');
            await expect(
                page.getByLabel('Passwort', { exact: true }),
            ).toHaveValue('');
        },
        error: async (page) => {
            await openPasswordForm(page);
            await page
                .getByRole('textbox', { name: 'Benutzername oder E-Mail' })
                .fill('nobody');
            await page
                .getByLabel('Passwort', { exact: true })
                .fill('not-the-password');
            await page
                .getByRole('button', { name: 'Anmelden', exact: true })
                .click();
            await expect(
                page.getByText(
                    'Anmeldung fehlgeschlagen. Prüfe Namen und Passwort.',
                ),
            ).toBeVisible();
        },
    },
    // Task P12: the start page with a satellite, a failing service, an open invitation and the log of all that; then
    // the same page with nothing in any of them, handed to it (the states run in this order: the handed data stays).
    // Which account gets which card is tested with real records in tests/Feature/StartPageSectionsTest.php.
    Dashboard: {
        empty: showEmptyStartPage,
        filled: async (page) => {
            await seedStartPage(page);
            await expect(
                page.getByRole('heading', { name: 'Zustand', level: 2 }),
            ).toBeVisible();
            await expect(page.getByText('Keller').first()).toBeVisible();
            await expect(page.getByText('Sonarr HD').first()).toBeVisible();
        },
    },
    'Dashboard (phone)': {
        empty: showEmptyStartPage,
        filled: async (page) => {
            await seedStartPage(page);
            await expect(page.locator('.tr-tile-count').first()).toBeVisible();
        },
    },
    Status: {
        filled: async (page) => {
            await seedStartPage(page);
            await expect(
                page.getByRole('row', { name: /Keller/ }),
            ).toBeVisible();
            await expect(
                page.getByRole('row', { name: /Sonarr HD/ }),
            ).toBeVisible();
        },
    },
    'Status (phone)': {
        filled: async (page) => {
            await seedStartPage(page);
            await expect(
                page
                    .getByRole('list', { name: 'Dienste' })
                    .getByText('Sonarr HD'),
            ).toBeVisible();
        },
    },
    // Task 21: a fresh instance has no media share, so the catalogue says so and offers the way forward.
    Catalog: {
        empty: async (page) => {
            await expect(
                page.getByText('Noch nichts im Katalog', { exact: true }),
            ).toBeVisible();
        },
    },
    'Catalog (phone)': {
        empty: async (page) => {
            await expect(
                page.getByText('Noch nichts im Katalog', { exact: true }),
            ).toBeVisible();
        },
    },
    // At least the operator of the sign-in is listed. Filled: one open
    // invitation, made through its dialog; empty: every open one revoked
    // through the detail dialog (task 10).
    Users: {
        filled: async (page) => {
            await expect(
                page
                    .getByRole('cell', { name: 'e2e-operator' })
                    .or(page.getByText('e2e-operator'))
                    .first(),
            ).toBeVisible();
            // A table on a wide screen, a list of cards on a phone.
            const table = control(page, 'table:Offene Einladungen');
            if (!(await table.isVisible())) {
                await page.getByRole('button', { name: 'Einladen' }).click();
                const create = page.getByRole('dialog', {
                    name: 'Nutzer einladen',
                });
                await create
                    .getByRole('textbox', { name: 'Notiz oder Name' })
                    .fill('Noa');
                await create
                    .getByRole('button', { name: 'Einladung erstellen' })
                    .click();
                const done = page.getByRole('dialog', {
                    name: 'Einladung für Noa erstellt',
                });
                await expect(done.getByText('/invite#')).toBeVisible();
                await done.getByRole('button', { name: 'Fertig' }).click();
            }
            await expect(table).toBeVisible();
        },
        empty: async (page) => {
            const open = page.getByRole('button', {
                name: /^Einladung für .* öffnen$/,
            });
            while ((await open.count()) > 0) {
                await open.first().click();
                const detail = page.getByRole('dialog', {
                    name: /^Einladung für /,
                });
                await detail
                    .getByRole('button', { name: 'Einladung widerrufen' })
                    .click();
                await detail
                    .getByRole('button', { name: 'Widerrufen', exact: true })
                    .click();
                await expect(detail).toBeHidden();
            }
            await expect(
                page.getByText('Keine offenen Einladungen'),
            ).toBeVisible();
        },
    },
    // An own role "Mitbetreuer" between the built-in ones, as on the artboard.
    Roles: {
        filled: async (page) => {
            await ensureOwnRole(page);
        },
    },
    // An entry exists once the own role is created (role.create).
    'Audit log': {
        filled: async (page) => {
            await ensureOwnRole(page);
            await page.goto('/audit');
            await expect(
                page.getByRole('table', { name: 'Protokolleinträge' }),
            ).toBeVisible();
        },
    },
    // At least one token, created through the form as on the artboard; its
    // detail with the danger zone opens with the list.
    'API tokens': {
        filled: async (page) => {
            const table = page.getByRole('table', { name: 'Bestehende Token' });
            if ((await table.count()) === 0) {
                await page
                    .getByRole('textbox', { name: 'Name' })
                    .fill('Katalog-Export');
                await page
                    .getByRole('radio', { name: 'Arr-Anbindung' })
                    .check();
                await page
                    .getByRole('button', { name: 'Token erzeugen' })
                    .click();
                await expect(
                    page.getByRole('heading', {
                        name: '„Katalog-Export“ erzeugt',
                    }),
                ).toBeVisible();
            }
            await expect(table).toBeVisible();
        },
    },
    // The settings of a fresh instance: every field shows its default.
    'General settings': {
        filled: async (page) => {
            await expect(page.getByLabel('Anzeigename')).toHaveValue(
                'Tesserarr',
            );
        },
    },
    // A friend without an address on an instance that has not allowed
    // addresses yet: the field is there, locked, and says why.
    'My account': {
        empty: async (page) => {
            await expect(
                page.getByRole('textbox', { name: 'E-Mail (optional)' }),
            ).toBeDisabled();
            await expect(
                page.getByText(
                    'Der Betreiber hat Konto-Adressen nicht freigegeben.',
                    { exact: false },
                ),
            ).toBeVisible();
        },
    },
    // Task 12: the operator with an authenticator app and recovery codes.
    'My account (operator)': {
        filled: async (page) => {
            await expect(page.getByText(/von 10 Codes übrig\./)).toBeVisible();
            await expect(page.getByText(/^Eingerichtet am /)).toBeVisible();
        },
    },
    // Task 12: the switch for everybody, and the fixed rule for operators.
    'Sign-in settings': {
        filled: async (page) => {
            await expect(
                page.getByRole('checkbox', {
                    name: /Zweiter Faktor für alle Pflicht/,
                }),
            ).toBeVisible();
            await expect(
                page.getByRole('checkbox', {
                    name: /Betreiber immer mit zweitem Faktor/,
                }),
            ).toBeDisabled();
        },
    },
    // The page of an account (issue #284) is opened for the colleague: only another account has the whole danger zone.
    // The new share, the open links and the rules of a share show the data of their boards, handed to the page
    // (e2e/support/board-data.ts).
    'User detail': { filled: openColleagueAccount },
    'User detail (phone)': { filled: openColleagueAccount },
    'New media share': { filled: showPlexProposals },
    'Connections (open)': { filled: showOpenConnections },
    'Rules of a share': {
        filled: async (page) => {
            await openShareRules(page);
            await showShareRules(page, 'filled');
        },
        empty: async (page) => {
            await openShareRules(page);
            await showShareRules(page, 'empty');
        },
    },
    // At least one share, made through its page as on the artboard; the
    // folder is one the e2e image holds and the app may read.
    'Media shares': {
        filled: async (page) => {
            const table = page.getByRole('table', { name: 'Medienfreigaben' });
            if ((await table.count()) === 0) {
                // Made on the page of its own (task 22b); the folder is one the e2e image holds (Dockerfile).
                await page.goto('/media-shares/new');
                // With a Plex connection (the setup tests leave one) the page opens on "Aus Plex übernehmen".
                await page.getByRole('radio', { name: 'Von Hand' }).click();
                const form = page.locator('#tr-media-share-create');
                await form.getByLabel('Name der Freigabe').fill('Serien');
                await form
                    .getByLabel('Ordner auf diesem Server')
                    .fill('/srv/media-test/artboard');
                await form
                    .getByRole('button', { name: 'Medienfreigabe anlegen' })
                    .click();
            }
            await expect(table).toBeVisible();
        },
    },
    // At least one satellite, registered through its dialog as on the artboard,
    // and its detail open: the canvas selects "Altes NAS".
    Satellites: {
        filled: async (page) => {
            const table = page.getByRole('table', {
                name: 'Registrierte Satelliten',
            });
            // Other browser tests register satellites of their own: look for this one.
            const canvas = table.getByRole('link', {
                name: 'Altes NAS',
                exact: true,
            });
            if ((await canvas.count()) === 0) {
                await page
                    .getByRole('button', {
                        name: 'Satellit registrieren',
                        exact: true,
                    })
                    .click();
                const dialog = page.getByRole('dialog', {
                    name: 'Satellit registrieren',
                });
                await dialog
                    .getByLabel('Name des Satelliten')
                    .fill('Altes NAS');
                await dialog
                    .getByRole('button', { name: 'Satellit registrieren' })
                    .click();
            }
            await expect(canvas).toBeVisible();
            await canvas.click();
        },
    },
    // At least one connection, made through its form as the artboard shows (Sonarr HD).
    Connections: {
        filled: async (page) => {
            if (
                (await page
                    .getByRole('link', { name: /Sonarr HD/ })
                    .count()) === 0
            ) {
                await createSonarrHd(page);
                await page.goto('/connections');
            }
            await expect(
                page.getByRole('link', { name: /Sonarr HD/ }),
            ).toBeVisible();
        },
    },
    'Friend share (open in Plex)': { filled: showFriendShares },
    // A friend nothing has been shared with yet; then one share handed to the page.
    'Friend home': {
        filled: showFriendShares,
        empty: async (page) => {
            await expect(
                page.getByRole('heading', {
                    name: 'Was mit dir geteilt wird',
                    level: 1,
                }),
            ).toBeVisible();
        },
    },
};

// The phone views are the same pages: they put them into the states of the desktop views.
stateFixtures['Login (phone)'] = stateFixtures.Login;
stateFixtures['Connections (phone)'] = stateFixtures.Connections;
stateFixtures['Friend home (phone)'] = stateFixtures['Friend home'];

stateFixtures['My account (phone)'] = stateFixtures['My account (operator)'];
stateFixtures['General settings (phone)'] = stateFixtures['General settings'];
stateFixtures['Users (phone)'] = stateFixtures.Users;
stateFixtures['New media share (phone)'] = stateFixtures['New media share'];

/** Creates the own role "Mitbetreuer" on /roles unless it exists already. */
export async function ensureOwnRole(page: Page): Promise<void> {
    await page.goto('/roles');
    const remove = page.getByRole('button', {
        name: 'Rolle „Mitbetreuer“ löschen',
    });
    if ((await remove.count()) === 0) {
        await page.getByRole('button', { name: 'Rolle anlegen' }).click();
        await page
            .getByRole('dialog')
            .getByLabel('Name der Rolle')
            .fill('Mitbetreuer');
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Rolle anlegen' })
            .click();
        // A run of the same view at another size may have created it meanwhile: then the form says the name is taken.
        const refused = page.locator('[role="dialog"] [aria-invalid="true"]');
        await expect(remove.or(refused).first()).toBeVisible();
        // Loaded anew either way, so the gate meets the page as it opens: no dialog, the focus at its start.
        await page.goto('/roles');
    }
    await expect(remove).toBeVisible();
}

type AriaRole = Parameters<Page['getByRole']>[0];

/** Finds a control written `role:name` (see ArtboardExpectation). */
export function control(page: Page, spec: string): Locator {
    const at = spec.indexOf(':');
    if (at < 1) {
        throw new Error(`artboard control "${spec}" is not written role:name`);
    }
    const role = spec.slice(0, at);
    const name = spec.slice(at + 1);

    if (role === 'password' || role === 'masked') {
        return page
            .getByLabel(name, { exact: true })
            .and(page.locator('input[type="password"]'));
    }
    // A list of rows is a table on a wide screen and a list of cards on a phone (DataList, issue #282): the artboard
    // names the table, and either one is it.
    if (role === 'table') {
        return page
            .getByRole('table', { name, exact: true })
            .or(
                page
                    .locator('ul.tr-cards')
                    .and(page.getByRole('list', { name, exact: true })),
            );
    }

    return page.getByRole(role as AriaRole, { name, exact: true });
}

/**
 * Asserts that the page shows every heading and control of the artboard, each
 * exactly once. Fails with the name of the first one that is missing.
 */
export async function assertArtboard(
    page: Page,
    exp: ArtboardExpectation,
): Promise<void> {
    for (const heading of exp.headings) {
        await expect(
            page.getByRole('heading', { name: heading, exact: true }),
            `artboard heading "${heading}" is shown`,
        ).toHaveCount(1);
    }
    for (const spec of exp.controls) {
        const found = control(page, spec);
        await expect(found, `artboard control "${spec}" is shown`).toHaveCount(
            1,
        );
        await expect(
            found,
            `artboard control "${spec}" is visible`,
        ).toBeVisible();
    }
}

/**
 * Asserts what only this state of the artboard shows: every heading and
 * control exactly once and visible, every text visible.
 */
export async function assertStateElements(
    page: Page,
    state: ArtboardState,
    elements: ArtboardStateElements[ArtboardState],
): Promise<void> {
    for (const heading of elements?.headings ?? []) {
        await expect(
            page.getByRole('heading', { name: heading, exact: true }),
            `state "${state}" shows the heading "${heading}"`,
        ).toHaveCount(1);
    }
    for (const spec of elements?.controls ?? []) {
        const found = control(page, spec);
        await expect(
            found,
            `state "${state}" shows the control "${spec}"`,
        ).toHaveCount(1);
        await expect(
            found,
            `state "${state}" shows the control "${spec}" visibly`,
        ).toBeVisible();
    }
    for (const text of elements?.texts ?? []) {
        await expect(
            page.getByText(text, { exact: true }),
            `state "${state}" shows the text "${text}"`,
        ).toBeVisible();
    }
}

/** States of `inState` that the view never enters (not in `expect.states`). */
export function unreachableStates(view: {
    expect: ArtboardExpectation;
    inState?: ArtboardStateElements;
}): string[] {
    return Object.keys(view.inState ?? {}).filter(
        (state) => !view.expect.states.includes(state as ArtboardState),
    );
}

/**
 * Puts the view into each state of its artboard in turn; a state without a
 * fixture fails. In each state the whole expectation holds, plus what only
 * that state shows (`inState`).
 */
export async function assertArtboardStates(
    page: Page,
    view: {
        name: string;
        path: string;
        expect: ArtboardExpectation;
        inState?: ArtboardStateElements;
    },
): Promise<void> {
    expect(
        unreachableStates(view),
        `view "${view.name}" lists only its own states in inState`,
    ).toEqual([]);
    for (const state of view.expect.states) {
        const fixture = stateFixtures[view.name]?.[state];
        expect(
            fixture,
            `view "${view.name}" has a fixture for the state "${state}"`,
        ).toBeDefined();
        await page.goto(view.path);
        await fixture!(page);
        // The artboard holds in every state, not only on the first render.
        await assertArtboard(page, view.expect);
        await assertStateElements(page, state, view.inState?.[state]);
    }
}
