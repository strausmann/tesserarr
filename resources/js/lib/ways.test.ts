// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    disconnectBlocked,
    identityLabel,
    linkBody,
    targetLabel,
    unlinkUrl,
} from './ways';
import type { Ways } from './ways';

const t = (
    key: string,
    replace: Record<string, string | number> = {},
): string =>
    `${key}${Object.keys(replace).length ? JSON.stringify(replace) : ''}`;

describe('sign-in methods of the account', () => {
    it('names an identity by its provider, else by its kind', () => {
        expect(
            identityLabel(
                { id: 1, method: 'oidc', name: 'Home', linked_at: null },
                t,
            ),
        ).toBe('Home');
        expect(
            identityLabel(
                { id: 2, method: 'oidc', name: null, linked_at: null },
                t,
            ),
        ).toBe('account.ways.removed_provider');
        expect(
            identityLabel(
                { id: 3, method: 'plex', name: null, linked_at: null },
                t,
            ),
        ).toBe('identities.method.plex');
        expect(
            identityLabel(
                { id: 4, method: 'plex', name: '', linked_at: null },
                t,
            ),
        ).toBe('identities.method.plex');
    });

    it('labels a connect button with the provider or the method', () => {
        expect(
            targetLabel({ method: 'oidc', provider: 'home', name: 'Home' }, t),
        ).toBe('account.ways.connect_with{"name":"Home"}');
        expect(
            targetLabel({ method: 'header', provider: null, name: null }, t),
        ).toBe('account.ways.connect_with{"name":"identities.method.header"}');
    });

    it('builds the link body with a provider only where there is one', () => {
        expect(
            linkBody({ method: 'oidc', provider: 'home', name: 'Home' }),
        ).toEqual({ method: 'oidc', provider: 'home' });
        expect(
            linkBody({ method: 'plex', provider: null, name: null }),
        ).toEqual({ method: 'plex' });
    });

    it('addresses an identity by its id', () => {
        expect(
            unlinkUrl({ id: 7, method: 'oidc', name: null, linked_at: null }),
        ).toBe('/account/identities/7');
    });

    it('blocks disconnecting only the last usable identity, never a stale one', () => {
        const ways = (only: boolean) =>
            ({
                password: false,
                passkeys: 0,
                identities: [],
                only,
                targets: [],
            }) as Ways;
        const live = {
            id: 1,
            method: 'oidc',
            name: 'Home',
            linked_at: null,
            usable: true,
        };
        const stale = { ...live, id: 2, usable: false };

        expect(disconnectBlocked(ways(true), live)).toBe(true);
        expect(disconnectBlocked(ways(true), stale)).toBe(false);
        expect(disconnectBlocked(ways(false), live)).toBe(false);
        // An answer from an older server without the flag stays blocked.
        expect(
            disconnectBlocked(ways(true), { ...live, usable: undefined }),
        ).toBe(true);
    });
});
