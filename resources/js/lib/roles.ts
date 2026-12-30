// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

type Translate = (key: string) => string;

export const isBuiltInRole = (name: string | null): boolean =>
    name === 'operator' || name === 'user';

const comparable = (name: string): string =>
    name.normalize('NFKC').replace(/\s+/g, ' ').trim().toLocaleLowerCase();

/**
 * The name a role is shown with. An own role that reads like a built-in one (made before such names were refused)
 * says that it is an own role.
 */
export function roleName(name: string | null, t: Translate): string {
    if (name === null) {
        return t('users.no_role');
    }
    if (isBuiltInRole(name)) {
        return t(`roles.name.${name}`);
    }
    const builtIn = ['operator', 'user'].map((role) =>
        comparable(t(`roles.name.${role}`)),
    );

    return builtIn.includes(comparable(name))
        ? `${name} (${t('roles.own')})`
        : name;
}
