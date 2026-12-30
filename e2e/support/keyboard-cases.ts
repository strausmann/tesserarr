// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, request } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { signInAs } from './gate';
import { label, labelContains, labelStart, labelWith } from './lang';
import type { Role } from './views';

// The cases of e2e/keyboard.spec.ts: one for every dialog, search field and combobox of the interface (issue #11).
// With the on-screen keyboard open, the focused field, its first option and the main buttons of a dialog stay in
// sight (CONTRIBUTING.md, "Web UI: the on-screen keyboard and inputs"); what does not fit above the keyboard has to
// be reachable by scrolling inside the dialog or the page (`reachable`). `covers` names the usages (see
// e2e/support/keyboard-surfaces.ts) a case stands for: the guard of the spec fails for a dialog, search or combobox
// that no case names, so a new one cannot arrive without its case. A real device check on Android/Chrome and
// iPhone/Safari stays part of the release acceptance.
//
// A case runs once, in every mode of keyboardModes one after the other. It makes the data it needs once (`prepare`),
// the page is opened anew for each mode (`open`, at the normal screen size) and the data goes away in `cleanup`. The
// spec runs the cleanup in a context of its own after the case, whatever happened: a case that ran into its timeout
// has no page left, and the shares, roles and invitations it made would break the cases and the specs after it.
// Names of test data start with PREFIX, so a cleanup finds what an earlier, interrupted run left.
//
// Content is long on purpose: names at the length of their field, ending in one word without a break opportunity,
// so a dialog title or a list entry that cannot wrap, and a dialog that does not scroll inside, show up as a frame
// outside the screen (spec: `expectFrameInSight`).
//
// What no case can measure: the popup of a native `<select>` and of a `<datalist>`. The browser draws it outside of
// the page (no element to ask for a box), so for those controls a case checks the field and what the page offers
// around it, never the first option. The first option of a list the page draws itself (a `Segmented` radio group)
// is checked in `rename a media share`.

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
    /** The usages (`<file>#<kind>:<key>`, from keyboard-surfaces.ts) whose dialog, search or combobox this case checks. */
    covers: string[];
    /** Where the case starts. */
    path: string;
    as: Role;
    /** The case needs the media shares of the group (`memo.share`, `memo.share2`); the spec makes and removes them. */
    needs?: 'shares';
    /** Makes what the case needs, once, at the normal screen size, on the page of `path`. */
    prepare?(page: Page, memo: Memo): Promise<void>;
    /** Brings the page into the state the check starts from; runs for every mode, at the normal screen size. */
    open?(page: Page, memo: Memo): Promise<void>;
    /** Opens the interface, puts the focus into the field and types; returns what must stay in sight. */
    focus(page: Page, memo: Memo): Promise<InSight>;
    /** Takes away what `prepare` or the case made. Runs in a context of its own, whatever the check found. */
    cleanup?(page: Page, memo: Memo): Promise<void>;
};

/** Every name of test data starts with this, so a cleanup (and a sweep after an interrupted run) finds it. */
export const PREFIX = 'E2E keyboard';

/** The version button at the foot of the navigation ("Tesserarr 1.2 · About and licences"). */
const ABOUT_BUTTON = /About and licences|Über und Lizenzen/;

/**
 * Whether the thing shows up within a few seconds. A cleanup asks this and not `count()`: the list may still be
 * drawing when the page has loaded, and a cleanup that finds "nothing" too early leaves its data behind for every
 * test after it.
 */
async function appears(what: Locator): Promise<boolean> {
    return what
        .first()
        .waitFor({ state: 'visible', timeout: 3000 })
        .then(() => true)
        .catch(() => false);
}

/**
 * A name of test data at the length limit of its field: a stamp, then one word with no break opportunity. A dialog
 * title built around it has to wrap it, or the frame leaves the screen.
 */
function longName(kind: string, limit: number): string {
    const head = `${PREFIX} ${kind} ${Date.now().toString(36)} `;

    return head + 'Unbroken'.repeat(20).slice(0, limit - head.length);
}

/** The buttons of the dialog's footer, left to right (the main buttons of the dialog). */
async function footerButtons(dialog: Locator): Promise<Locator[]> {
    const buttons = dialog.locator('.tr-dialog-footer button');
    await expect(buttons.first()).toBeVisible();

    return Array.from({ length: await buttons.count() }, (_, i) =>
        buttons.nth(i),
    );
}

/** Makes a media share through its form by hand; the folder is one the e2e image holds. */
export async function createShare(
    page: Page,
    name: string,
    folder = 'a',
): Promise<void> {
    await page.goto('/media-shares/new');
    const form = page.locator('#tr-media-share-create');
    await form
        .getByRole('textbox', { name: label('media_shares.name_label') })
        .fill(name);
    await form
        .getByRole('textbox', { name: labelStart('media_shares.root_label') })
        .fill(`/srv/media-test/${folder}`);
    await form
        .getByRole('button', { name: label('media_shares.create') })
        .click();
    await expect(
        page.getByRole('row', { name: new RegExp(name) }),
    ).toBeVisible();
}

/**
 * Removes every media share whose name starts with the prefix (what this run made and what an interrupted one left):
 * the next case creates a share on the same folder, and so do other specs.
 */
export async function removeShares(page: Page): Promise<void> {
    await page.goto('/media-shares');
    // The removal is in the danger zone of the page a row opens (issue #282): open the share, remove it there.
    // Only the name of a row: the chevron beside it carries the same accessible name.
    const open = page
        .getByRole('link', {
            name: labelWith('media_shares.rules', 'name', `${PREFIX} share`),
        })
        .and(page.locator('.tr-row-link'));
    const remove = labelWith('media_shares.remove', 'name', `${PREFIX} share`);
    if (await appears(open)) {
        while ((await open.count()) > 0) {
            const before = await open.count();
            await open.first().click();
            await page.getByRole('button', { name: remove }).click();
            await page
                .getByRole('dialog')
                .getByRole('button', { name: remove })
                .click();
            await expect(page).toHaveURL(/\/media-shares$/);
            await expect(open).toHaveCount(before - 1);
        }
    }
    await expect(
        page.getByRole('row', { name: new RegExp(`${PREFIX} share`) }),
    ).toHaveCount(0);
}

/** Revokes every open invitation whose button name matches, on the users page. */
async function revokeInvitations(page: Page, name: RegExp): Promise<void> {
    await page.goto('/users');
    const open = page.getByRole('button', { name });
    if (await appears(open)) {
        while ((await open.count()) > 0) {
            const before = await open.count();
            await open.first().click();
            await page
                .getByRole('button', {
                    name: label('invitations.detail.revoke'),
                })
                .click();
            await page
                .getByRole('button', {
                    name: label('invitations.detail.revoke_now'),
                })
                .click();
            await expect(open).toHaveCount(before - 1);
        }
    }
}

/** Removes what a list page offers through a button and a confirmation, until none is left. */
async function removeEach(open: Locator, confirm: Locator): Promise<void> {
    if (await appears(open)) {
        while ((await open.count()) > 0) {
            const before = await open.count();
            await open.first().click();
            await confirm.click();
            await expect(open).toHaveCount(before - 1);
        }
    }
}

/**
 * The account "E2E Colleague" exists, with its authenticator app and passkey, once someone has signed in as it
 * (E2eLoginController); signing in through a request context of its own leaves the browser's session alone, and
 * restores what a case took from it.
 */
async function equipColleague(page: Page): Promise<void> {
    const context = await request.newContext({
        baseURL: new URL(page.url()).origin,
    });
    await context.get('/_testing/login/colleague');
    await context.dispose();
}

async function openColleague(page: Page): Promise<void> {
    await equipColleague(page);
    await page.goto('/users');
    // The row has two links to the same place, the name and the chevron; the name is the first.
    await page.getByRole('link', { name: 'E2E Colleague' }).first().click();
}

/** Removes the connection of the page it is on, through the confirmation. */
async function removeConnections(page: Page, name: string): Promise<void> {
    await page.goto('/connections');
    const link = page.getByRole('link', { name: new RegExp(name) });
    if (await appears(link)) {
        while ((await link.count()) > 0) {
            const before = await link.count();
            await link.first().click();
            await page
                .getByRole('button', { name: label('connections.remove') })
                .first()
                .click();
            await page
                .getByRole('dialog')
                .getByRole('button', { name: label('connections.remove_now') })
                .click();
            await expect(page).toHaveURL(/\/connections$/);
            // A connection shows up in more than one place of the list: fewer than before, not exactly one less.
            await expect.poll(() => link.count()).toBeLessThan(before);
        }
    }
}

const longNote = (name: string) =>
    new RegExp(name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

/** Makes one invitation whose note is a long name, and closes the dialog that shows its link. */
async function makeInvitee(page: Page, memo: Memo): Promise<void> {
    memo.invitee = longName('guest', 100);
    await page
        .getByRole('button', { name: label('invitations.invite') })
        .first()
        .click();
    const dialog = page.getByRole('dialog', {
        name: label('invitations.create.title'),
    });
    await dialog
        .getByRole('textbox', { name: labelStart('invitations.create.note') })
        .fill(memo.invitee);
    await footerButtons(dialog).then((buttons) => buttons[1].click());
    await page
        .getByRole('dialog', {
            name: label('invitations.done.title', { name: memo.invitee }),
        })
        .getByRole('button', { name: label('invitations.done.close') })
        .click();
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
        covers: [
            'resources/js/components/invitations/Invitations.svelte#dialog:invitations.create.title',
        ],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
            });
            const field = dialog.getByRole('textbox', {
                name: labelStart('invitations.create.note'),
            });
            await field.focus();
            await page.keyboard.type('Noa');

            return {
                field,
                buttons: await footerButtons(dialog),
            };
        },
    },
    {
        // The error of a note that is too long: a message in the dialog that has to stay reachable, above the buttons.
        name: 'new invitation with an error message',
        covers: [],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
            });
            const field = dialog.getByRole('textbox', {
                name: labelStart('invitations.create.note'),
            });
            await field.fill(`${PREFIX} ${'N'.repeat(300)}`);
            const buttons = await footerButtons(dialog);
            await buttons[1].click();
            // The message under the field (`aria-describedby` of the field), not a banner of the dialog.
            const error = dialog.locator('.tr-field-error').first();
            await expect(error).toBeVisible();
            await field.focus();

            return { field, buttons, reachable: [error] };
        },
        // A note the server accepted after all would leave an invitation; the case must not.
        cleanup: async (page) =>
            revokeInvitations(page, new RegExp(`${PREFIX} N`)),
    },
    {
        // Clearly longer than the case with one message: a note of 600 characters, an address and the key section open
        // (a textarea of five rows), so the dialog has to scroll inside in the short modes with margin to spare. The
        // server answers the note only; the extra height is the point.
        name: 'new invitation with several error messages',
        covers: [],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
            });
            const field = dialog.getByRole('textbox', {
                name: labelStart('invitations.create.note'),
            });
            await field.fill(`${PREFIX} ${'N'.repeat(600)}`);
            await dialog
                .getByRole('textbox', {
                    name: /^(Send the link to \(optional\)|Link senden an \(optional\))$/,
                })
                .fill('sam@example.org');
            // The key section opens with an email address; a text that is no key gets its own error.
            await dialog.locator('summary').click();
            await dialog.locator('#invitation-key').fill('this is no key');
            const buttons = await footerButtons(dialog);
            await buttons[1].click();
            const errors = dialog.locator('.tr-field-error');
            await expect(errors.first()).toBeVisible();
            await field.focus();

            return { field, buttons, reachable: [errors.last()] };
        },
        // A note the server accepted after all would leave an invitation; the case must not.
        cleanup: async (page) =>
            revokeInvitations(page, new RegExp(`${PREFIX} N`)),
    },
    {
        // Task 12: the first code of a new authenticator app, below its QR code.
        name: 'authenticator app set up anew',
        covers: ['resources/js/components/account/TotpSetup.svelte#dialog:n1'],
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
        covers: [],
        path: '/users',
        as: 'operator',
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('invitations.invite') })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.create.title'),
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
        covers: [],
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
        covers: [],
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
            'resources/js/layouts/app/AppSidebarLayout.svelte#dialog:nav.drawer',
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
        // The tallest dialog without a field: its last control, the licence of the font, has to be reachable.
        name: 'about dialog',
        covers: [
            'resources/js/components/AboutDialog.svelte#dialog:about.title',
        ],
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
                reachable: [
                    dialog.getByRole('link', {
                        name: label('about.fonts.licence'),
                    }),
                ],
            };
        },
    },
    {
        name: 'confirmation with a code',
        covers: [
            'resources/js/components/account/ConfirmDialog.svelte#dialog:confirmation.title',
        ],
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
        covers: ['resources/js/pages/admin/Roles.svelte#dialog:roles.create'],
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
        covers: [
            'resources/js/pages/admin/Roles.svelte#dialog:roles.delete_confirm.title',
        ],
        path: '/roles',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.role = longName('role', 64);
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
        cleanup: async (page) => {
            await page.goto('/roles');
            const role = labelWith('roles.delete', 'role', `${PREFIX} role`);
            const open = page.getByRole('button', { name: role });
            while ((await appears(open)) && (await open.count()) > 0) {
                const before = await open.count();
                // Deleting uses up a fresh proof; every sign-in of the fixture holds one (ADR-0030).
                await signInAs(page, 'operator');
                await page.goto('/roles');
                await open.first().click();
                await page
                    .getByRole('dialog')
                    .getByRole('button', { name: role })
                    .click();
                await expect(open).toHaveCount(before - 1);
            }
            // A selector that matches nothing would look like a list without leftovers: ask the page itself.
            await expect(page.getByText(`${PREFIX} role`)).toHaveCount(0);
        },
    },
    {
        name: 'register a satellite',
        covers: [
            'resources/js/pages/admin/Satellites.svelte#dialog:satellites.register',
        ],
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
        covers: [
            'resources/js/pages/admin/Satellites.svelte#dialog:satellites.revoke_title',
        ],
        path: '/satellites',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.satellite = longName('satellite', 80);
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
        cleanup: async (page) => {
            // A revoked satellite stays in the list, as the one of e2e/satellites.spec.ts does.
            await page.goto('/satellites');
            await removeEach(
                page.getByRole('button', {
                    name: labelWith(
                        'satellites.revoke',
                        'name',
                        `${PREFIX} satellite`,
                    ),
                }),
                page.getByRole('dialog').getByRole('button', {
                    name: label('satellites.revoke_now'),
                }),
            );
        },
    },
    {
        // The first option of a list the page draws itself (a radio group of the dialog): in sight, like the field.
        name: 'rename a media share',
        covers: [
            'resources/js/pages/admin/MediaShares.svelte#dialog:media_shares.rename',
        ],
        path: '/media-shares',
        as: 'operator',
        needs: 'shares',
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

            return {
                field,
                firstOption: dialog.getByRole('radio').first(),
                buttons: await footerButtons(dialog),
            };
        },
    },
    {
        name: 'remove a media share',
        // The removal is in the danger zone of the page a row opens (issue #282), not in the row.
        covers: [
            'resources/js/pages/admin/Grants.svelte#dialog:media_shares.remove_confirm.title',
        ],
        path: '/media-shares',
        as: 'operator',
        needs: 'shares',
        open: async (page, memo) => {
            await page
                .getByRole('link', {
                    name: label('media_shares.rules', { name: memo.share }),
                })
                .and(page.locator('.tr-row-link'))
                .click();
            await expect(
                page.getByRole('button', {
                    name: label('media_shares.remove', { name: memo.share }),
                }),
            ).toBeVisible();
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
    },
    {
        // Two shares exist, so the catalogue offers its list of shares (a native select) beside the search.
        name: 'search in the catalogue',
        covers: [
            'resources/js/pages/Catalog.svelte#search:catalog.search',
            'resources/js/pages/Catalog.svelte#combobox:n1',
            'resources/js/layouts/app/AppSidebarLayout.svelte#dialog:n1',
        ],
        path: '/catalog',
        as: 'operator',
        needs: 'shares',
        focus: async (page) => {
            const field = page.getByRole('searchbox', {
                name: label('catalog.search'),
            });
            // Below 720 px the page has no field: the magnifier of the top bar opens the search as a dialog (#285).
            // With the keyboard open, its field and its close button stay in sight.
            if (!(await field.isVisible())) {
                await page
                    .locator('header')
                    .getByRole('button', { name: label('search.open') })
                    .click();
                const dialog = page.getByRole('dialog', {
                    name: label('search.catalog.label'),
                });
                const inDialog = dialog.getByRole('searchbox');
                await inDialog.focus();
                await page.keyboard.type('alpha');

                return {
                    field: inDialog,
                    buttons: [
                        dialog.getByRole('button', {
                            name: label('common.cancel'),
                        }),
                    ],
                };
            }
            await field.focus();
            await page.keyboard.type('alpha');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('combobox', {
                        name: label('catalog.share'),
                    }),
                ],
            };
        },
    },
    {
        name: 'search in the shares',
        covers: [
            'resources/js/pages/Shares.svelte#search:n1',
            'resources/js/pages/Shares.svelte#search:n2',
        ],
        path: '/shared',
        as: 'operator',
        needs: 'shares',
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
    },
    {
        name: 'rules of a share: searches and the account and sort lists',
        covers: [
            'resources/js/pages/admin/Grants.svelte#search:grants.search_all',
            'resources/js/pages/admin/Grants.svelte#search:grants.filter_level',
            'resources/js/pages/admin/Grants.svelte#combobox:grants.for_user',
            'resources/js/pages/admin/Grants.svelte#combobox:grants.sort',
        ],
        path: '/media-shares',
        as: 'operator',
        needs: 'shares',
        open: async (page, memo) => {
            await page
                .getByRole('link', {
                    name: label('media_shares.rules', { name: memo.share }),
                })
                .and(page.locator('.tr-row-link'))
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
    },
    {
        name: 'time zone of the instance',
        // The input with `list=` (n1) and the datalist that offers its options (n2) are one widget.
        covers: [
            'resources/js/pages/admin/settings/General.svelte#combobox:n1',
            'resources/js/pages/admin/settings/General.svelte#combobox:n2',
        ],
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
        covers: [],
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
        // The confirmation before a provider is removed. The provider is made through the form (the e2e sign-in holds
        // the proof for it) and the dialog is opened, not confirmed: the cleanup removes it after a new sign-in.
        name: 'remove an OIDC provider',
        covers: [
            'resources/js/components/settings/OidcProviders.svelte#dialog:oidc.remove_confirm.title',
        ],
        path: '/settings/sign-in',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.provider = longName('provider', 80);
            await page.getByRole('button', { name: label('oidc.add') }).click();
            await page
                .getByRole('textbox', {
                    name: label('oidc.field.display_name'),
                })
                .fill(memo.provider);
            await page
                .getByRole('textbox', { name: label('oidc.field.issuer') })
                .fill('https://auth.example.org/application/o/keyboard/');
            await page
                .getByRole('textbox', { name: label('oidc.field.client_id') })
                .fill('keyboard');
            await page
                .getByLabel(label('oidc.field.client_secret'))
                .fill('synthetic-e2e-secret');
            await page
                .getByRole('button', { name: label('oidc.save') })
                .click();
            await expect(
                page.getByRole('link', { name: memo.provider }),
            ).toBeVisible();
        },
        open: async (page, memo) => {
            await page.getByRole('link', { name: memo.provider }).click();
            await page
                .getByRole('button', {
                    name: label('oidc.remove', { name: memo.provider }),
                })
                .click();
        },
        focus: async (page, memo) => {
            const dialog = page.getByRole('dialog', {
                name: label('oidc.remove_confirm.title', {
                    name: memo.provider,
                }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
        cleanup: async (page) => {
            // Removing needs a fresh second factor; the sign-in of the cleanup context brings one.
            await page.goto('/settings/sign-in');
            const provider = page.getByRole('link', {
                name: new RegExp(`^${PREFIX} provider`),
            });
            if (await appears(provider)) {
                while ((await provider.count()) > 0) {
                    const before = await provider.count();
                    const remove = labelWith(
                        'oidc.remove',
                        'name',
                        `${PREFIX} provider`,
                    );
                    await provider.first().click();
                    await page.getByRole('button', { name: remove }).click();
                    await page
                        .getByRole('dialog')
                        .getByRole('button', { name: remove })
                        .click();
                    await expect(provider).toHaveCount(before - 1);
                }
            }
            await expect(page.getByText(`${PREFIX} provider`)).toHaveCount(0);
        },
    },
    {
        // The expiry of a token is a native list: the case checks that the field and the list stay reachable (the
        // popup of a native select is not an element the page can be asked about).
        name: 'new API token',
        covers: ['resources/js/components/tokens/TokenForm.svelte#combobox:n1'],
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
                    page.getByRole('combobox', {
                        name: label('tokens.expires'),
                    }),
                    page.getByRole('button', { name: label('tokens.create') }),
                ],
            };
        },
    },
    {
        name: 'revoke an API token',
        covers: [
            'resources/js/components/tokens/TokenManager.svelte#dialog:tokens.revoke_title',
        ],
        path: '/tokens',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.token = longName('token', 100);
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
                page.getByRole('link', { name: memo.token }).first(),
            ).toBeVisible();
        },
        open: async (page, memo) => {
            await page.getByRole('link', { name: memo.token }).first().click();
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
        cleanup: async (page) => {
            await page.goto('/tokens');
            const row = page.getByRole('link', {
                name: new RegExp(`^${PREFIX} token`),
            });
            if (await appears(row)) {
                while ((await row.count()) > 0) {
                    const before = await row.count();
                    await row.first().click();
                    await page
                        .getByRole('button', { name: label('tokens.revoke') })
                        .click();
                    await page
                        .getByRole('dialog')
                        .getByRole('button', {
                            name: label('tokens.revoke_now'),
                        })
                        .click();
                    await expect(row).toHaveCount(before - 1);
                }
            }
        },
    },
    {
        name: 'new connection',
        covers: [],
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
        covers: [
            'resources/js/pages/admin/ConnectionEdit.svelte#dialog:connections.remove_title',
        ],
        path: '/admin/connections/new/sonarr',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.connection = longName('Sonarr', 80);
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
            memo.connectionUrl = page.url();
        },
        open: async (page, memo) => {
            await page.goto(memo.connectionUrl);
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
        cleanup: async (page) => removeConnections(page, `${PREFIX} Sonarr`),
    },
    {
        // The dialog after an invitation was made: the link and the buttons. The invitation is made for every mode.
        name: 'invitation just created',
        covers: [
            'resources/js/components/invitations/Invitations.svelte#dialog:invitations.done.title',
        ],
        path: '/users',
        as: 'operator',
        open: async (page, memo) => {
            memo.invitee = longName('guest', 100);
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
        cleanup: async (page) =>
            revokeInvitations(page, new RegExp(`${PREFIX} guest`)),
    },
    {
        // The detail with the revoke question open: the long name a second time in the question and one more button,
        // clearly taller than the plain detail.
        name: 'detail of an invitation with the revoke question open',
        covers: [],
        path: '/users',
        as: 'operator',
        prepare: makeInvitee,
        focus: async (page, memo) => {
            await page
                .getByRole('button', { name: longNote(memo.invitee) })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.detail.title', { name: memo.invitee }),
            });
            await expect(dialog).toBeVisible();
            await dialog
                .getByRole('button', {
                    name: label('invitations.detail.revoke'),
                })
                .click();
            const confirm = dialog.getByRole('button', {
                name: label('invitations.detail.revoke_now'),
            });
            await expect(confirm).toBeVisible();

            return {
                field: dialog.getByRole('heading').first(),
                buttons: [dialog.locator('[data-dialog-close]')],
                reachable: [confirm],
            };
        },
        cleanup: async (page) =>
            revokeInvitations(page, new RegExp(`${PREFIX} guest`)),
    },
    {
        name: 'detail of an invitation',
        covers: [
            'resources/js/components/invitations/Invitations.svelte#dialog:invitations.detail.title',
        ],
        path: '/users',
        as: 'operator',
        prepare: makeInvitee,
        focus: async (page, memo) => {
            await page
                .getByRole('button', { name: longNote(memo.invitee) })
                .first()
                .click();
            const dialog = page.getByRole('dialog', {
                name: label('invitations.detail.title', { name: memo.invitee }),
            });
            await expect(dialog).toBeVisible();

            // No field here, so no keyboard opens: the focus sits on the revoke button below the long title, and
            // what has to stay in sight is the title; the button has to be reachable by scrolling inside.
            return {
                field: dialog.getByRole('heading').first(),
                buttons: [dialog.locator('[data-dialog-close]')],
                reachable: [
                    dialog.getByRole('button', {
                        name: label('invitations.detail.revoke'),
                    }),
                ],
            };
        },
        cleanup: async (page) =>
            revokeInvitations(page, new RegExp(`${PREFIX} guest`)),
    },
    {
        name: 'second factor of a colleague',
        covers: [
            'resources/js/components/users/SecondFactors.svelte#dialog:users.mfa.reset_title',
        ],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await equipColleague(page);
        },
        open: async (page) => {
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
        // What the reset shows: the one-time link of the recovery invitation. The reset takes the authenticator app
        // of the colleague; the sign-in as the colleague gives it back (E2eLoginController).
        name: 'link of the recovery invitation after a reset',
        covers: [
            'resources/js/components/users/SecondFactors.svelte#dialog:invitations.recovery.title',
        ],
        path: '/users',
        as: 'operator',
        open: async (page) => {
            await openColleague(page);
        },
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('users.mfa.reset') })
                .click();
            const ask = page.getByRole('dialog', {
                name: labelStart('users.mfa.reset_title', { name: '' }),
            });
            await ask
                .getByRole('button', { name: label('users.mfa.reset_confirm') })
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
        cleanup: async (page) => {
            await equipColleague(page);
            await revokeInvitations(
                page,
                labelContains('invitations.recovery_for', {
                    name: 'E2E Colleague',
                }),
            );
        },
    },
    {
        name: 'recovery invitation for a colleague',
        covers: [
            'resources/js/components/invitations/RecoveryInvitation.svelte#dialog:invitations.recovery.title',
        ],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await equipColleague(page);
        },
        open: async (page) => {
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
            revokeInvitations(
                page,
                labelContains('invitations.recovery_for', {
                    name: 'E2E Colleague',
                }),
            ),
    },
    {
        // The question before removing an account (issue #284): it is opened, never answered.
        name: 'question before removing a colleague',
        covers: [
            'resources/js/components/users/RemoveAccount.svelte#dialog:users.remove.title',
        ],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await equipColleague(page);
        },
        open: async (page) => {
            await openColleague(page);
        },
        focus: async (page) => {
            await page
                .getByRole('button', { name: label('users.remove.button') })
                .click();
            const dialog = page.getByRole('dialog', {
                name: labelContains('users.remove.title', {
                    name: 'E2E Colleague',
                }),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
    },
    {
        // The second factor an open page asks for (ADR-0029): the server's refusal is played to the version check.
        name: 'second factor needed on an open page',
        covers: [
            'resources/js/components/DoorDialog.svelte#dialog:mfa.door.title',
        ],
        path: '/account',
        as: 'operator',
        focus: async (page) => {
            await page.route('**/api/v1/app/version', (route) =>
                route.fulfill({
                    status: 403,
                    json: {
                        error: 'mfa_required',
                        next: 'challenge',
                        background: false,
                    },
                }),
            );
            await page.evaluate(() =>
                window.dispatchEvent(new Event('online')),
            );
            const dialog = page.getByRole('dialog', {
                name: label('mfa.door.title'),
            });
            await expect(dialog).toBeVisible();

            return {
                field: dialog.locator(':focus'),
                buttons: await footerButtons(dialog),
            };
        },
    },
    {
        // The role of an account, on the page of the account (not in the list: issue #282): a native select.
        name: 'role of an account on its page',
        covers: [
            'resources/js/pages/admin/UserDetail.svelte#combobox:users.role_of',
        ],
        path: '/users',
        as: 'operator',
        prepare: async (page) => {
            await equipColleague(page);
        },
        open: async (page) => {
            await openColleague(page);
        },
        focus: async (page) => {
            const field = page.getByRole('combobox').first();
            await expect(field).toBeVisible();
            await field.focus();

            return { pan: true, field, buttons: [] };
        },
    },
    {
        // The choice of a role on a phone, where the matrix is turned round: a native select.
        name: 'role of the permission list on a phone',
        covers: ['resources/js/pages/admin/Roles.svelte#combobox:roles.pick'],
        path: '/roles',
        as: 'operator',
        focus: async (page) => {
            // The choice of a role exists below 900 px only; a wide window shows the matrix, where the first button of the page stands in.
            const pick = page.getByRole('combobox', {
                name: label('roles.pick'),
            });
            await page.waitForLoadState('networkidle');
            const field =
                (await pick.count()) > 0
                    ? pick
                    : page.getByRole('main').getByRole('button').first();
            await expect(field).toBeVisible();
            await field.focus();

            return { pan: true, field, buttons: [] };
        },
    },
    {
        // The filters of the history: two native lists and the search field.
        name: 'filters of the history',
        covers: [
            'resources/js/pages/admin/Audit.svelte#combobox:n1',
            'resources/js/pages/admin/Audit.svelte#combobox:n2',
            'resources/js/pages/admin/Audit.svelte#search:audit.what',
        ],
        path: '/audit',
        as: 'operator',
        focus: async (page) => {
            const field = page.getByRole('searchbox').first();
            await field.focus();
            await page.keyboard.type('login');

            return {
                pan: true,
                field,
                buttons: [],
                reachable: [
                    page.getByRole('combobox').first(),
                    page.getByRole('combobox').nth(1),
                ],
            };
        },
    },
    {
        name: 'rename a passkey',
        covers: ['resources/js/pages/account/Security.svelte#dialog:n1'],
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
        covers: [
            'resources/js/components/account/ConnectedWays.svelte#dialog:n1',
        ],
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
        covers: [],
        path: '/media-shares/new',
        as: 'operator',
        prepare: async (page, memo) => {
            memo.connection = longName('Plex', 80);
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
        },
        open: async (page, memo) => {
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
        cleanup: async (page) => removeConnections(page, `${PREFIX} Plex`),
    },
];
