// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test } from '@playwright/test';
import { labelStart, labelWith } from './support/lang';

// The name helpers of the browser tests, no browser: a cleanup that looks for the test data of an interrupted run
// has to find it in both languages, whatever text the key has after the name.

test.describe('labelWith', () => {
    test('finds a name that starts with the prefix, with the text after it', () => {
        const role = labelWith('roles.delete', 'role', 'E2E keyboard role');
        expect(role.test('Delete role “E2E keyboard role 1a2b Unbroken”')).toBe(
            true,
        );
        expect(role.test('Rolle „E2E keyboard role 1a2b“ löschen')).toBe(true);
        const name = labelWith('media_shares.remove', 'name', 'E2E keyboard');
        expect(name.test('E2E keyboard share 1a2b entfernen')).toBe(true);
        expect(name.test('Remove E2E keyboard share 1a2b')).toBe(true);
    });

    test('does not find another name or another action', () => {
        const role = labelWith('roles.delete', 'role', 'E2E keyboard role');
        expect(role.test('Delete role “Helpers”')).toBe(false);
        expect(role.test('Delete the role “E2E keyboard role 1a2b”?')).toBe(
            false,
        );
    });

    test('labelStart stops at the end of the filled name, which is why it is not used for this', () => {
        const start = labelStart('roles.delete', { role: 'E2E keyboard role' });
        expect(start.test('Delete role “E2E keyboard role 1a2b”')).toBe(false);
    });
});
