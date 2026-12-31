// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import { roleName } from './roles';

const words: Record<string, string> = {
    'roles.name.operator': 'Betreiber',
    'roles.name.user': 'Nutzer',
    'roles.own': 'eigene Rolle',
    'users.no_role': 'keine Rolle',
};
const t = (key: string) => words[key] ?? key;

describe('roleName', () => {
    it.each([
        ['operator', 'Betreiber'],
        ['user', 'Nutzer'],
        ['Familie', 'Familie'],
        [null, 'keine Rolle'],
    ])('shows %s as %s', (name, shown) => {
        expect(roleName(name, t)).toBe(shown);
    });

    it.each(['Nutzer', 'betreiber', 'Nutzer '])(
        'says that the own role %s is one, as it reads like a built-in role',
        (name) => {
            expect(roleName(name, t)).toBe(`${name} (eigene Rolle)`);
        },
    );
});
