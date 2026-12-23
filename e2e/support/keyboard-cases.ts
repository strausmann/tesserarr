// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { label, labelContains, labelStart } from './lang';
import type { Role } from './views';

// The cases of e2e/keyboard.spec.ts: one for every dialog, search field and combobox of the interface (issue #11).
// With the on-screen keyboard open, the focused field, its first option and the main buttons of a dialog stay in
// sight (CONTRIBUTING.md, "Web UI: the on-screen keyboard and inputs"); what does not fit above the keyboard has to
// be reachable by scrolling inside the dialog or the page (`reachable`). `covers` names the source files a case
// stands for: the guard of the spec fails for a dialog, search or combobox file that no case names
// (e2e/support/keyboard-surfaces.ts), so a new one cannot arrive without its case. A real device check on
// Android/Chrome and iPhone/Safari stays part of the release acceptance.
//
// A case that needs data makes it in `prepare` (before the screen gets short) and takes it away in `cleanup`,
// which runs after the check, passed or not: other browser tests count on empty lists (the catalogue says "no media
// share yet", the satellites page lists only its own).

/** What must be in sight with the keyboard open, and what must be reachable by scrolling. */
export type InSight = {
    field: Locator;
    firstOption?: Locator;
    buttons: Locator[];
    /** Controls that need not fit above the keyboard but must be reachable: scrolled to, they are in sight. */
    reachable?: Locator[];
    /**
     * The field sits on the page and not in a dialog. Where the keyboard covers the page (iOS), the browser pans the
     * visual viewport to a focused field, so the field must lie inside the layout viewport and be scrollable into it;
     * a dialog is sized to the visible area and has no such help.
     */
    pan?: boolean;
};

/** Names a case remembers between its steps (the share it made, the role it made). */
export type Memo = Record<string, string>;

export type KeyboardCase = {
    name: string;
    /** The source files (relative to the repository) whose dialog, search or combobox this case checks. */
    covers: string[];
    /** Where the case starts. */
    path: string;
    as: Role;
    /** Makes what the case needs, at the normal screen size, before the keyboard is simulated. */
    prepare?(page: Page, memo: Memo): Promise<void>;
    /** Opens the interface, puts the focus into the field and types; returns what must stay in sight. */
    focus(page: Page, memo: Memo): Promise<InSight>;
    /** Takes away what `prepare` or the case made. Runs at the normal screen size, whatever the check found. */
    cleanup?(page: Page, memo: Memo): Promise<void>;
};

/** The version button at the foot of the navigation ("Tesserarr 1.2 · About and licences"). */
const ABOUT_BUTTON = /About and licences|Über und Lizenzen/;

/**
 * Whether the thing shows up within a few seconds. A cleanup asks this and not `count()`: the list may still be
 * drawing when the page has loaded, and a cleanup that finds "nothing" too early leaves its data behind for every
 * test after it (the media share of one case blocked the creation in the next).
 */
async function appears(what: Locator): Promise<boolean> {
    return what
        .first()
        .waitFor({ state: 'visible', timeout: 5000 })
        .then(() => true)
        .catch(() => false);
}

const unique = (prefix: string) => `${prefix} ${Date.now().toString(36)}`;

/** The buttons of the dialog's footer, left to right (the main buttons of the dialog). */
async function footerButtons(dialog: Locator): Promise<Locator[]> {
    const buttons = dialog.locator('.tr-dialog-footer button');
    await expect(buttons.first()).toBeVisible();

    return Array.from({ length: await buttons.count() }, (_, i) =>
        buttons.nth(i),
    );
}

/** Makes a media share through its form by hand; the folder is one the e2e image holds. */
async function createShare(page: Page, name: string): Promise<void> {
    await page.goto('/media-shares/new');
    const form = page.locator('#tr-media-share-create');
    await form
        .getByRole('textbox', { name: label('media_shares.name_label') })
        .fill(name);
    await form
        .getByRole('textbox', { name: labelStart('media_shares.root_label') })
        .fill('/srv/media-test/a');
    await form
        .getByRole('button', { name: label('media_shares.create') })
        .click();
    await expect(
        page.getByRole('row', { name: new RegExp(name) }),
    ).toBeVisible();
}

async function removeShare(page: Page, name: string): Promise<void> {
    await page.goto('/media-shares');
    const open = page.getByRole('button', {
        name: label('media_shares.remove', { name }),
    });
    if (await appears(open)) {
        await open.click();
        await page
            .getByRole('dialog')
            .getByRole('button', {
                name: label('media_shares.remove', { name }),
            })
            .click();
        await expect(open).toHaveCount(0);
    }
    // Nothing of this case stays: the next one creates a share on the same folder, and so do other specs.
    await expect(page.getByRole('row', { name: new RegExp(name) })).toHaveCount(
        0,
    );
}

/** Revokes the open invitation whose button name matches, on the users page, when it is still there. */
async function revokeInvitation(page: Page, name: RegExp): Promise<void> {
    await page.goto('/users');
    const open = page.getByRole('button', { name });
    if (await appears(open)) {
        await open.click();
        await page
            .getByRole('button', { name: label('invitations.detail.revoke') })
            .click();
        await page
            .getByRole('button', {
                name: label('invitations.detail.revoke_now'),
            })
            .click();
        await expect(open).toHaveCount(0);
    }
}

/**
 * The account "E2E Colleague" exists once someone has signed in as it (E2eLoginController); signing in through a
 * request context of its own leaves the browser's session alone.
 */
async function openColleague(page: Page): Promise<void> {
    const context = await request.newContext({
        baseURL: new URL(page.url()).origin,
    });
    await context.get('/_testing/login/colleague');
    await context.dispose();
    await page.goto('/users');
    await page.getByRole('link', { name: 'E2E Colleague' }).click();
}

export const keyboardCases: KeyboardCase[] = [
    {
        // The reference layout: shows that the cases fail when the visible-area
        // logic is wrong. The Tesserarr interfaces add theirs from task 7 on.
        name: 'reference dialog with a combobox (fixture)',
        covers: [],
        path: '/_fixtures/keyboard-dialog.html',
        as: 'guest',
        focus: async (page) => {
            await page.getByRole('button', { name: 'Add share' }).click();
            const dialog = page.getByRole('dialog', { name: 'Add share' });
            const field = dialog.getByRole('combobox', { name: 'Folder' });
            await expect(field).toBeFocused();
            await page.keyboard.type('s');

            return {
                field,
                firstOption: dialog.getByRole('option').first(),
                buttons: [
                    dialog.getByRole('button', { name: 'Cancel' }),
                    dialog.getByRole('button', { name: 'Save' }),
                ],
            };
        },
    },
    {
        // Task 10: the note of a new invitation (Users.dc.html).
        name: 'new invitation',
        covers: ['resources/js/components/invitations/Invitations.svelte'],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: /^(Invite|Einladen)$/ })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: /^(Invite a user|Nutzer einladen)$/,
            });
            const field = dialog.getByRole('textbox', {
                name: /^(Note or name|Notiz oder Name)$/,
            });
            await field.focus();
            await page.keyboard.type('Noa');

            return {
                field,
                buttons: [
                    dialog.getByRole('button', {
                        name: /^(Cancel|Abbrechen)$/,
                    }),
                    dialog.getByRole('button', {
                        name: /^(Create invitation|Einladung erstellen)$/,
                    }),
                ],
            };
        },
    },
    {
        // Task 12: the first code of a new authenticator app, below its QR code.
        name: 'authenticator app set up anew',
        covers: ['resources/js/components/account/TotpSetup.svelte'],
        path: '/account',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: /^(Set up anew|Neu einrichten)$/ })
                .click();
            const dialog = page.getByRole('dialog', {
                name: /^(Set up the authenticator app anew|Authenticator-App neu einrichten)$/,
            });
            const field = dialog.getByRole('textbox', {
                name: /^(Code from the authenticator app|Code aus der Authenticator-App)$/,
            });
            await field.focus();
            await page.keyboard.type('123456');

            return {
                field,
                buttons: [
                    dialog.getByRole('button', {
                        name: /^(Confirm and switch on|Bestätigen und einschalten)$/,
                    }),
                ],
            };
        },
    },
    {
        // Task 10a: the address the invitation is mailed to, below the note.
        name: 'invitation mailed to an address',
        covers: ['resources/js/components/invitations/Invitations.svelte'],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: /^(Invite|Einladen)$/ })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: /^(Invite a user|Nutzer einladen)$/,
            });
            const field = dialog.getByRole('textbox', {
                name: /^(Send the link to \(optional\)|Link senden an \(optional\))$/,
            });
            await field.focus();
            await page.keyboard.type('sam@example.org');

            return {
                field,
                buttons: [
                    dialog.getByRole('button', {
                        name: /^(Create invitation|Einladung erstellen)$/,
                    }),
                ],
            };
        },
    },
    {
        // Task 10: the redemption page without a link in the address, where
        // the link is pasted (Invite-Phone.dc.html).
        name: 'pasted invitation link',
        covers: ['resources/js/pages/auth/Redeem.svelte'],
        path: '/invite',
        as: 'guest',
        focus: async (page) => {
            const field = page.getByRole('textbox', {
                name: /^(Invitation link|Einladungslink)$/,
            });
            await field.focus();
            await page.keyboard.type('https://tesserarr.example.org/invite#');

            return {
                field,
                buttons: [
                    page.getByRole('button', {
                        name: /^(Open invitation|Einladung öffnen)$/,
                    }),
                ],
            };
        },
    },
    {
        // Task 22b: the form by hand of a new media share (a page, not a dialog): the folder field and the button
        // stay in sight with the keyboard open. Without a Plex connection the page opens on this form.
        name: 'new media share by hand',
        covers: ['resources/js/pages/admin/MediaShareNew.svelte'],
        path: '/media-shares/new',
        as: 'operator',
        focus: async (page) => {
            const form = page.locator('#tr-media-share-create');
            const field = form.getByRole('textbox', {
                name: /^(Folder on this server|Ordner auf diesem Server)/,
            });
            await field.focus();
            await page.keyboard.type('/srv/media-test/a');

            return {
                field,
                buttons: [
                    form.getByRole('button', {
                        name: /^(Create media share|Medienfreigabe anlegen)$/,
                    }),
                ],
            };
        },
    },
    {
        // The phone menu is a dialog; on a wide screen the same navigation is the sidebar. Either way the sign-out and
        // the version button at its foot stay reachable on a short screen (the menu scrolls inside).
        name: 'main navigation and its foot',
        covers: [
            'resources/js/layouts/app/AppSidebarLayout.svelte',
            'resources/js/components/AboutDialog.svelte',
        ],
        path: '/dashboard',
        as: 'operator',
        focus: async (page) => {
            const menu = page.getByRole('button', { name: label('nav.open') });
            let scope: Locator;
            if (await menu.isVisible()) {
                await menu.click();
                scope = page.getByRole('dialog', { name: label('nav.drawer') });
            } else {
                scope = page.getByRole('complementary', {
                    name: label('nav.drawer'),
                });
            }

            return {
                field: scope.getByRole('link').first(),
                buttons: [],
                reachable: [
                    scope.getByRole('button', { name: label('nav.sign_out') }),
                    scope.getByRole('button', { name: ABOUT_BUTTON }),
                ],
            };
        },
    },
    {
        name: 'about dialog',
        covers: ['resources/js/components/AboutDialog.svelte'],
        path: '/dashboard',
        as: 'operator',
        focus: async (page) => {
            const menu = page.getByRole('button', { name: label('nav.open') });
            if (await menu.isVisible()) {
                await menu.click();
            }
            await page
                .getByRole('button', { name: ABOUT_BUTTON })
                .filter({ visible: true })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('about.title'),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: [dialog.locator('[data-dialog-close]')],
            };
        },
    },
    {
        name: 'confirmation with a code',
        covers: ['resources/js/components/account/ConfirmDialog.svelte'],
        path: '/account',
        as: 'operator',
        focus: async (page) => {
            // Taking the app away asks for a fresh code first; the operator has none for it.
            await page
                .getByRole('button', { name: label('account.totp.remove') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('confirmation.title'),
            });
            const field = dialog.getByRole('textbox', {
                name: label('confirmation.code'),
            });
            await field.focus();
            await page.keyboard.type('123456');

            return {
                field,
                buttons: [
                    dialog.locator('.tr-confirm-main'),
                    dialog.getByRole('button', {
                        name: label('confirmation.cancel'),
                    }),
                ],
            };
        },
    },
    {
        name: 'new role',
        covers: ['resources/js/pages/admin/Roles.svelte'],
        path: '/roles',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('roles.create') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('roles.create'),
            });
            const field = dialog.getByRole('textbox', {
                name: label('roles.name_label'),
            });
            await field.focus();
            await page.keyboard.type('Helpers');

            return { field, buttons: await footerButtons(dialog) };
        },
    },
    {
        name: 'delete a role',
        covers: ['resources/js/pages/admin/Roles.svelte'],
        path: '/roles',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.role = unique('P7a role');
            await page
                .getByRole('button', { name: label('roles.create') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('roles.create'),
            });
            await dialog
                .getByRole('textbox', { name: label('roles.name_label') })
                .fill(memo.role);
            await footerButtons(dialog).then((buttons) => buttons[1].click());
            await expect(
                page.getByRole('button', {
                    name: label('roles.delete', { role: memo.role }),
                }),
            ).toBeVisible();
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', {
                    name: label('roles.delete', { role: memo.role }),
                })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('roles.delete_confirm.title', { role: memo.role }),
            });

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) => {
            await page.goto('/roles');
            const open = page.getByRole('button', {
                name: label('roles.delete', { role: memo.role }),
            });
            if (await appears(open)) {
                await open.click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', {
                        name: label('roles.delete', { role: memo.role }),
                    })
                    .click();
                await expect(open).toHaveCount(0);
            }
        },
    },
    {
        name: 'register a satellite',
        covers: ['resources/js/pages/admin/Satellites.svelte'],
        path: '/satellites',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('satellites.register') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('satellites.register'),
            });
            const field = dialog.getByRole('textbox', {
                name: label('satellites.name_label'),
            });
            await field.focus();
            await page.keyboard.type('Garage');

            return { field, buttons: await footerButtons(dialog) };
        },
    },
    {
        name: 'revoke a satellite',
        covers: ['resources/js/pages/admin/Satellites.svelte'],
        path: '/satellites',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.satellite = unique('P7a satellite');
            await page
                .getByRole('button', { name: label('satellites.register') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('satellites.register'),
            });
            await dialog
                .getByRole('textbox', { name: label('satellites.name_label') })
                .fill(memo.satellite);
            await footerButtons(dialog).then((buttons) => buttons[1].click());
            await expect(
                page.getByRole('button', {
                    name: label('satellites.revoke', { name: memo.satellite }),
                }),
            ).toBeVisible();
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', {
                    name: label('satellites.revoke', { name: memo.satellite }),
                })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('satellites.revoke_title', {
                    name: memo.satellite,
                }),
            });

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) => {
            // A revoked satellite stays in the list, as the one of e2e/satellites.spec.ts does.
            await page.goto('/satellites');
            const open = page.getByRole('button', {
                name: label('satellites.revoke', { name: memo.satellite }),
            });
            if (await appears(open)) {
                await open.click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', {
                        name: label('satellites.revoke_now'),
                    })
                    .click();
                await expect(open).toHaveCount(0);
            }
        },
    },
    {
        name: 'rename a media share',
        covers: ['resources/js/pages/admin/MediaShares.svelte'],
        path: '/media-shares',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.share = unique('P7a share');
            await createShare(page, memo.share);
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', {
                    name: label('media_shares.rename', { name: memo.share }),
                })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('media_shares.rename', { name: memo.share }),
            });
            const field = dialog.getByRole('textbox', {
                name: label('media_shares.name_label'),
            });
            await field.focus();
            await page.keyboard.type(' two');

            return { field, buttons: await footerButtons(dialog) };
        },
        cleanup: async (page, memo) => removeShare(page, memo.share),
    },
    {
        name: 'remove a media share',
        covers: ['resources/js/pages/admin/MediaShares.svelte'],
        path: '/media-shares',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.share = unique('P7a share');
            await createShare(page, memo.share);
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', {
                    name: label('media_shares.remove', { name: memo.share }),
                })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('media_shares.remove_confirm.title', {
                    name: memo.share,
                }),
            });

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) => removeShare(page, memo.share),
    },
    {
        name: 'search in the catalogue',
        covers: ['resources/js/pages/Catalog.svelte'],
        path: '/media-shares',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.share = unique('P7a share');
            await createShare(page, memo.share);
            await page.goto('/catalog');
        },
        focus: async (page) => {
            const field = page.getByRole('searchbox', {
                name: label('catalog.search'),
            });
            await field.focus();
            await page.keyboard.type('alpha');

            return {
                pan: true,
                field,
                buttons: [],
            };
        },
        cleanup: async (page, memo) => removeShare(page, memo.share),
    },
    {
        name: 'search in the shares',
        covers: ['resources/js/pages/Shares.svelte'],
        path: '/media-shares',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.share = unique('P7a share');
            await createShare(page, memo.share);
            await page.goto('/shared');
        },
        focus: async (page) => {
            const field = page.getByRole('searchbox', {
                name: label('shares.search'),
            });
            await field.focus();
            await page.keyboard.type('alpha');

            return {
                pan: true,
                field,
                buttons: [],
            };
        },
        cleanup: async (page, memo) => removeShare(page, memo.share),
    },
    {
        name: 'rules of a share: searches and the account and sort lists',
        covers: ['resources/js/pages/admin/Grants.svelte'],
        path: '/media-shares',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.share = unique('P7a share');
            await createShare(page, memo.share);
            await page
                .getByRole('link', {
                    name: label('media_shares.rules', { name: memo.share }),
                })
                .click();
            await expect(
                page.getByRole('combobox', { name: label('grants.for_user') }),
            ).toBeVisible();
        },
        focus: async (page, memo) => {
            const field = page.getByRole('searchbox', {
                name: label('grants.search_all', { name: memo.share }),
            });
            await field.focus();
            await page.keyboard.type('alpha');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('searchbox', {
                        name: label('grants.filter_level'),
                    }),
                    page.getByRole('combobox', {
                        name: label('grants.for_user'),
                    }),
                    page.getByRole('combobox', { name: label('grants.sort') }),
                    page.getByRole('button', { name: label('grants.rescan') }),
                ],
            };
        },
        cleanup: async (page, memo) => removeShare(page, memo.share),
    },
    {
        name: 'time zone of the instance',
        covers: ['resources/js/pages/admin/settings/General.svelte'],
        path: '/settings/general',
        as: 'operator',
        focus: async (page) => {
            const field = page.getByRole('combobox', {
                name: label('general.label.time_zone'),
            });
            await field.focus();
            await field.fill('Europe/Ber');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('button', { name: label('general.save') }),
                ],
            };
        },
    },
    {
        name: 'new OIDC provider',
        covers: ['resources/js/components/settings/OidcProviders.svelte'],
        path: '/settings/sign-in',
        as: 'operator',
        focus: async (page) => {
            await page.getByRole('button', { name: label('oidc.add') }).click();
            const field = page.getByRole('textbox', {
                name: label('oidc.field.display_name'),
            });
            await field.focus();
            await page.keyboard.type('Home');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('button', { name: label('oidc.save') }),
                ],
            };
        },
    },
    {
        name: 'new API token',
        covers: ['resources/js/components/tokens/TokenForm.svelte'],
        path: '/tokens',
        as: 'operator',
        focus: async (page) => {
            const field = page.getByRole('textbox', {
                name: label('tokens.name'),
            });
            await field.focus();
            await page.keyboard.type('Backup script');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('button', { name: label('tokens.create') }),
                ],
            };
        },
    },
    {
        name: 'revoke an API token',
        covers: ['resources/js/components/tokens/TokenManager.svelte'],
        path: '/tokens',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.token = unique('P7a token');
            await page
                .getByRole('textbox', { name: label('tokens.name') })
                .fill(memo.token);
            await page
                .getByRole('checkbox', { name: /catalog\.browse/ })
                .check();
            await page
                .getByRole('button', { name: label('tokens.create') })
                .click();
            await expect(
                page.getByRole('link', { name: memo.token }),
            ).toBeVisible();
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', { name: label('tokens.revoke') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('tokens.revoke_title', { name: memo.token }),
            });

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) => {
            await page.goto('/tokens');
            const row = page.getByRole('link', { name: memo.token });
            if (await appears(row)) {
                await row.click();
                await page
                    .getByRole('button', { name: label('tokens.revoke') })
                    .click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', { name: label('tokens.revoke_now') })
                    .click();
                await expect(row).toHaveCount(0);
            }
        },
    },
    {
        name: 'new connection',
        covers: ['resources/js/pages/admin/ConnectionEdit.svelte'],
        path: '/admin/connections/new/sonarr',
        as: 'operator',
        focus: async (page) => {
            const field = page.getByRole('textbox', {
                name: label('connections.address'),
                exact: true,
            });
            await field.focus();
            await page.keyboard.type('http://sonarr.example.invalid:8989');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('button', {
                        name: label('connections.create'),
                    }),
                ],
            };
        },
    },
    {
        name: 'remove a connection',
        covers: ['resources/js/pages/admin/ConnectionEdit.svelte'],
        path: '/admin/connections/new/sonarr',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.connection = unique('P7a Sonarr');
            await page
                .getByRole('textbox', { name: label('connections.name') })
                .fill(memo.connection);
            await page
                .getByRole('textbox', {
                    name: label('connections.address'),
                    exact: true,
                })
                .fill('http://sonarr.example.invalid:8989');
            await page
                .getByLabel(/^(API key|API-Schlüssel)/)
                .fill('e2e-fixture-not-a-secret');
            await page
                .getByRole('button', { name: label('connections.create') })
                .click();
            // The values are tested first, and this address never answers: keep it as it is.
            await page
                .getByRole('button', { name: label('connections.save_anyway') })
                .click({ timeout: 20_000 });
            await expect(
                page.getByRole('heading', { name: memo.connection, level: 1 }),
            ).toBeVisible();
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', { name: label('connections.remove') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('connections.remove_title', {
                    name: memo.connection,
                }),
            });

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) => {
            await page.goto('/connections');
            const link = page
                .getByRole('link', { name: new RegExp(memo.connection) })
                .first();
            if (await appears(link)) {
                await link.click();
                await page
                    .getByRole('button', { name: label('connections.remove') })
                    .first()
                    .click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', {
                        name: label('connections.remove_now'),
                    })
                    .click();
                await expect(page).toHaveURL(/\/connections$/);
            }
        },
    },
    {
        name: 'invitation just created',
        covers: ['resources/js/components/invitations/Invitations.svelte'],
        path: '/users',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.invitee = unique('P7a guest');
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
            });
            await dialog
                .getByRole('textbox', {
                    name: labelStart('invitations.create.note'),
                })
                .fill(memo.invitee);
            await footerButtons(dialog).then((buttons) => buttons[1].click());
        },
        focus: async (page, memo) => {
            const dialog = page.getByRole('dialog', {
                name: label('invitations.done.title', { name: memo.invitee }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page, memo) =>
            revokeInvitation(page, new RegExp(memo.invitee)),
    },
    {
        name: 'detail of an invitation',
        covers: ['resources/js/components/invitations/Invitations.svelte'],
        path: '/users',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.invitee = unique('P7a guest');
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
            });
            await dialog
                .getByRole('textbox', {
                    name: labelStart('invitations.create.note'),
                })
                .fill(memo.invitee);
            await footerButtons(dialog).then((buttons) => buttons[1].click());
            await page
                .getByRole('dialog', {
                    name: label('invitations.done.title', {
                        name: memo.invitee,
                    }),
                })
                .getByRole('button', { name: label('invitations.done.close') })
                .click();
        },
        focus: async (page, memo) => {
            await page
                .getByRole('button', { name: new RegExp(memo.invitee) })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.detail.title', { name: memo.invitee }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: [dialog.locator('[data-dialog-close]')],
                reachable: [
                    dialog.getByRole('button', {
                        name: label('invitations.detail.revoke'),
                    }),
                ],
            };
        },
        cleanup: async (page, memo) =>
            revokeInvitation(page, new RegExp(memo.invitee)),
    },
    {
        name: 'second factor of a colleague',
        covers: ['resources/js/components/users/SecondFactors.svelte'],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await openColleague(page);
        },
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('users.mfa.reset') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: labelStart('users.mfa.reset_title', { name: '' }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: [],
                reachable: [
                    dialog.getByRole('button', {
                        name: label('users.mfa.reset_confirm'),
                    }),
                ],
            };
        },
    },
    {
        name: 'recovery invitation for a colleague',
        covers: [
            'resources/js/components/invitations/RecoveryInvitation.svelte',
        ],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await openColleague(page);
        },
        focus: async (page) => {
            await page
                .getByRole('button', {
                    name: label('invitations.recovery.issue'),
                })
                .click();
            const dialog = page.getByRole('dialog', {
                name: labelStart('invitations.recovery.title', { name: '' }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page) =>
            revokeInvitation(
                page,
                labelContains('invitations.recovery_for', {
                    name: 'E2E Colleague',
                }),
            ),
    },
    {
        name: 'rename a passkey',
        covers: ['resources/js/pages/account/Security.svelte'],
        path: '/account',
        as: 'colleague',
        focus: async (page) => {
            await page
                .getByRole('button', { name: /E2E Key/ })
                .first()
                .click();
            const dialog = page.getByRole('dialog', { name: 'E2E Key' });
            const field = dialog.getByRole('textbox', {
                name: label('account.passkeys.name'),
            });
            await field.focus();
            await page.keyboard.type(' two');

            return {
                field,
                buttons: [
                    dialog.getByRole('button', {
                        name: label('account.passkeys.save_name'),
                    }),
                ],
                reachable: [
                    dialog.getByRole('button', {
                        name: label('account.passkeys.remove'),
                    }),
                ],
            };
        },
    },
    {
        name: 'let go of a way to sign in',
        covers: ['resources/js/components/account/ConnectedWays.svelte'],
        path: '/account',
        as: 'colleague',
        focus: async (page) => {
            await page
                .getByRole('button', {
                    name: labelStart('account.ways.edit', { name: '' }),
                })
                .first()
                .click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: [],
                reachable: [
                    dialog.getByRole('button', {
                        name: label('account.ways.disconnect'),
                    }),
                ],
            };
        },
    },
    {
        // The folders Plex knows (task 22b): the path field of a ticked folder and the button that creates the shares.
        // The Plex server is the stub of e2e/plex-stub (E2E_PLEX_URL).
        name: 'media shares taken over from Plex',
        covers: [
            'resources/js/pages/admin/MediaShareNew.svelte',
            'resources/js/components/media-shares/PlexFolderRow.svelte',
        ],
        path: '/media-shares/new',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.connection = unique('P7a Plex');
            await page.goto('/admin/connections/new/plex');
            await page
                .getByRole('textbox', { name: label('connections.name') })
                .fill(memo.connection);
            await page
                .getByRole('textbox', {
                    name: label('connections.address'),
                    exact: true,
                })
                .fill(
                    process.env.E2E_PLEX_URL ??
                        'http://plex-stub.invalid:32400',
                );
            await page
                .getByRole('button', { name: label('connections.create') })
                .click();
            await expect(
                page.getByRole('heading', { name: memo.connection, level: 1 }),
            ).toBeVisible();
            await page
                .getByLabel(label('connections.key_plex'))
                .fill('e2e-token');
            await page
                .getByRole('button', { name: label('connections.save') })
                .first()
                .click();
            await expect(
                page.getByText(/Signed in since|Angemeldet seit/),
            ).toBeVisible();
            await page.goto('/media-shares/new');
            await expect(
                page.getByRole('heading', { name: memo.connection }),
            ).toBeVisible();
        },
        focus: async (page) => {
            const row = page.locator('.tr-plexrow').first();
            await row
                .getByRole('checkbox', {
                    name: labelStart('media_shares.plex.take', { path: '' }),
                })
                .check();
            const field = row.getByRole('textbox', {
                name: label('media_shares.plex.path_here'),
            });
            await field.focus();
            await page.keyboard.type('/srv/media-test/a');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('button', {
                        name: /Create \d+ media shares?|\d+ Freigaben? anlegen/,
                    }),
                ],
            };
        },
        cleanup: async (page, memo) => {
            await page.goto('/connections');
            const link = page
                .getByRole('link', { name: new RegExp(memo.connection) })
                .first();
            if (await appears(link)) {
                await link.click();
                await page
                    .getByRole('button', { name: label('connections.remove') })
                    .first()
                    .click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', {
                        name: label('connections.remove_now'),
                    })
                    .click();
                await expect(page).toHaveURL(/\/connections$/);
            }
        },
    },
];
