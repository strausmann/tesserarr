// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from './support/test';
import type { Page } from '@playwright/test';
import { assertArtboard, seedOpenLink } from './support/artboard';
import { asPage } from './support/artboards/spec';
import { openConnections, showFriendShares } from './support/board-data';
import { withPageProps } from './support/page-props';
import { statusOpen } from './support/artboards/status-open';
import { catalogPlexOpen } from './support/artboards/catalog-plex-open';
import { invitePhone } from './support/artboards/invite-phone';
import { openLinksPhone } from './support/artboards/open-links-phone';
import { signInAs } from './support/gate';
import { newInvitation } from './support/header-portal';
import { assertPhoneRules } from './support/phone-rules';
import { connectPlex, plexStub, removeConnection } from './support/plex';

// The artboards that need data no view of the gate can leave behind (issue #285, e2e/support/bindings.ts): the
// invitation page of an instance with its own name, and the "Öffnen" boards with two Plex servers. A Plex connection
// left behind would change the catalogue and the new-share page of every later test, so these tests remove their own.

test.use({ locale: 'de-DE' });
test.describe.configure({ timeout: 150_000 });

const PHONE = { width: 390, height: 844 };
const DESKTOP = { width: 1440, height: 900 };
const SERVERS = ['Plex Wohnzimmer', 'Plex Medien-NAS'];

async function setInstanceName(page: Page, name: string): Promise<void> {
    await signInAs(page, 'operator');
    await page.goto('/settings/general');
    const field = page.getByRole('textbox', { name: 'Anzeigename' });
    if ((await field.inputValue()) === name) {
        return;
    }
    await field.fill(name);
    await page
        .getByRole('button', { name: 'Speichern', exact: true })
        .first()
        .click();
    await expect(page.getByText(/^Gespeichert\./)).toBeVisible();
}

async function connectServers(page: Page): Promise<void> {
    await page.setViewportSize(DESKTOP);
    await signInAs(page, 'operator');
    for (const name of SERVERS) {
        await connectPlex(page, name, plexStub);
    }
}

test.describe('on a phone', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true });

    // The name is a setting of the whole instance: it goes back after the test, passed or not.
    test.afterEach(async ({ page }) => {
        await setInstanceName(page, 'Tesserarr');
    });

    test('Invite-Phone: the first of the five steps welcomes by the name of the instance', async ({
        page,
        request,
    }) => {
        await setInstanceName(page, 'Medien-NAS');
        const link = await newInvitation(request, 'access');
        await page.context().clearCookies();

        await page.goto(link);

        await assertArtboard(page, invitePhone.expect);
        await assertPhoneRules(page);
    });
});

test('Status-Open: a service with an external address can be opened from the status page', async ({
    page,
}) => {
    await page.setViewportSize(DESKTOP);
    await signInAs(page, 'operator');
    await seedOpenLink(page);

    await page.goto('/status');

    // A link made from a real setting.
    await expect(
        page.getByRole('link', {
            name: 'Sonarr HD öffnen (öffnet in neuem Tab)',
        }),
    ).toBeVisible();

    // The board with all of its services, handed to the page (two Plex servers and a Syncthing are not made for it).
    await withPageProps(page, 'Status', { connections: openConnections });
    await page.reload();
    await assertArtboard(page, {
        ...statusOpen.expect,
        headings: asPage(statusOpen, statusOpen.expect.headings),
        controls: asPage(statusOpen, statusOpen.expect.controls),
    });
});

test.describe('with two Plex servers', () => {
    test.afterEach(async ({ page }) => {
        await page.setViewportSize(DESKTOP);
        await signInAs(page, 'operator');
        await page.goto('/connections');
        for (const name of SERVERS) {
            if (
                (await page
                    .getByRole('link', { name: new RegExp(name) })
                    .count()) > 0
            ) {
                await removeConnection(page, name);
                await page.goto('/connections');
            }
        }
    });

    test('Catalog-PlexLibrary-Open: the catalogue lists the libraries of both servers with their links', async ({
        page,
    }) => {
        await connectServers(page);

        await page.goto('/catalog');

        await expect(
            page.getByRole('heading', { name: SERVERS[1], exact: true }),
        ).toBeVisible({ timeout: 30_000 });
        await assertArtboard(page, catalogPlexOpen.expect);
        await expect(
            page.getByRole('link', {
                name: 'In Plex öffnen: Serien (öffnet in neuem Tab)',
            }),
        ).toHaveCount(2);
    });

    test.describe('on a phone', () => {
        test.use({ viewport: PHONE, hasTouch: true, isMobile: true });

        // Open-Links-Phone.dc.html is a collage: its "headings" name four places where a link opens something, not
        // headings of one page. Each place is held against the page it belongs to.
        test('Open-Links-Phone: each place of the collage offers its link', async ({
            page,
        }) => {
            await connectServers(page);
            // The board shows a Sonarr with an external address in the list and on its page.
            await seedOpenLink(page);
            await page.setViewportSize(PHONE);

            const places: Record<string, () => Promise<void>> = {
                Verbindungsliste: async () => {
                    await page.goto('/connections');
                    await expect(
                        page.getByRole('link', {
                            name: 'Sonarr HD öffnen (öffnet in neuem Tab)',
                        }),
                    ).toBeVisible();
                },
                'Verbindung: Feld Externe Adresse': async () => {
                    await page.goto('/admin/connections/sonarr-hd');
                    await expect(
                        page.getByRole('textbox', {
                            name: 'Externe Adresse (zum Öffnen im Browser)',
                        }),
                    ).toBeVisible();
                },
                Freundesicht: async () => {
                    await signInAs(page, 'friend');
                    await page.goto('/shared');
                    await showFriendShares(page);
                    await expect(
                        page.getByRole('link', {
                            name: 'In Plex öffnen: Serien (öffnet in neuem Tab)',
                        }),
                    ).toBeVisible();
                },
                'Katalog: Plex-Bibliothek': async () => {
                    await signInAs(page, 'operator');
                    await page.goto('/catalog');
                    await expect(
                        page
                            .getByRole('link', {
                                name: 'In Plex öffnen: Serien (öffnet in neuem Tab)',
                            })
                            .first(),
                    ).toBeVisible({ timeout: 30_000 });
                },
            };

            // A place added to the collage without a check here turns the test red.
            expect(Object.keys(places)).toEqual(openLinksPhone.expect.headings);
            for (const [place, check] of Object.entries(places)) {
                await test.step(place, async () => {
                    await check();
                    await assertPhoneRules(page);
                });
            }
        });
    });
});
