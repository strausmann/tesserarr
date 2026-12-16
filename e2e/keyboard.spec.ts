// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { serveFixtures } from './support/fixtures';
import { signInAs } from './support/gate';
import {
    expectInSight,
    installVisualViewport,
    keyboardModes,
    openKeyboard,
    prepareKeyboard,
} from './support/keyboard';
import type { Role } from './support/views';

// With the on-screen keyboard open, the focused field, its first option and
// the main buttons of a dialog stay in sight (CONTRIBUTING.md, "Web UI: the
// on-screen keyboard and inputs"). Every dialog, search and combobox adds a
// case to keyboardCases; each case runs in every mode of keyboardModes. A real
// device check on Android/Chrome and iPhone/Safari stays part of the release
// acceptance.

type InSight = { field: Locator; firstOption?: Locator; buttons: Locator[] };

type KeyboardCase = {
    name: string;
    path: string;
    as: Role;
    /** Opens the interface, puts the focus into the field and types; returns what must stay in sight. */
    focus(page: Page): Promise<InSight>;
};

export const keyboardCases: KeyboardCase[] = [
    {
        // The reference layout: shows that the cases fail when the visible-area
        // logic is wrong. The Tesserarr interfaces add theirs from task 7 on.
        name: 'reference dialog with a combobox (fixture)',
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
];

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
                await signInAs(page, kase.as);
                await page.goto(kase.path);
                await prepareKeyboard(page, mode);
                const seen = await kase.focus(page);
                await openKeyboard(page, mode);

                await expectInSight(seen.field, 'the focused field');
                if (seen.firstOption) {
                    await expectInSight(seen.firstOption, 'the first option');
                }
                for (const [i, button] of seen.buttons.entries()) {
                    await expectInSight(button, `main button ${i + 1}`);
                }
            });
        }
    }
});
