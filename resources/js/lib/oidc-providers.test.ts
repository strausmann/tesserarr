// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    emptyForm,
    formOf,
    needsProof,
    secretNeeded,
    payload,
    shortIssuer,
    slugFrom,
} from './oidc-providers';
import type { OidcProviderRow } from './oidc-providers';

const row: OidcProviderRow = {
    id: 3,
    slug: 'home',
    display_name: 'Home',
    issuer: 'https://auth.example.org/application/o/tesserarr/',
    client_id: 'tesserarr',
    has_secret: true,
    scopes: 'openid email',
    enabled: false,
    mfa_trust: 'trust_if_proven',
    max_age: 600,
    sort_order: 2,
    auto_link_by_verified_email: true,
    logo: null,
    users: 4,
    version: 'state-1',
    callback_url: 'https://tesserarr.example.org/auth/oidc/home/callback',
};

describe('the provider form', () => {
    it('starts empty with the safe defaults', () => {
        expect(emptyForm(5)).toMatchObject({
            enabled: true,
            mfa_trust: 'require_own',
            auto_link_by_verified_email: false,
            max_age: '300',
            sort_order: '5',
            client_secret: '',
        });
    });

    it('takes an existing provider without its secret', () => {
        expect(formOf(row)).toMatchObject({
            slug: 'home',
            client_secret: '',
            max_age: '600',
            auto_link_by_verified_email: true,
        });
    });

    it('sends numbers as numbers', () => {
        expect(payload(formOf(row))).toMatchObject({
            max_age: 600,
            sort_order: 2,
        });
    });
});

describe('shortIssuer', () => {
    it('keeps the host and the last segment', () => {
        expect(shortIssuer(row.issuer)).toBe('auth.example.org/…/tesserarr/');
        expect(shortIssuer('https://login.example.com/0000/v2.0')).toBe(
            'login.example.com/…/v2.0',
        );
        expect(shortIssuer('https://auth.example.org')).toBe(
            'auth.example.org/',
        );
        expect(shortIssuer('not a url')).toBe('not a url');
    });
});

describe('slugFrom', () => {
    it('makes a slug of the display name', () => {
        expect(slugFrom('Heim-Anmeldung')).toBe('heim-anmeldung');
        expect(slugFrom('  Büro & Co.  ')).toBe('buro-co');
        expect(slugFrom('x'.repeat(80))).toHaveLength(63);
    });
});

describe('secretNeeded', () => {
    const other = 'https://other.example.org/';

    it('asks for the secret for a new provider and for another issuer', () => {
        expect(secretNeeded(emptyForm(), null)).toBe(true);
        expect(secretNeeded(formOf(row), row)).toBe(false);
        expect(secretNeeded({ ...formOf(row), issuer: other }, row)).toBe(true);
        expect(secretNeeded({ ...formOf(row), client_id: 'other' }, row)).toBe(
            false,
        );
    });
});

describe('needsProof', () => {
    it('asks for a proof for a new provider and a changed security setting only', () => {
        expect(needsProof(emptyForm(), null)).toBe(true);
        expect(
            needsProof(
                {
                    ...formOf(row),
                    display_name: 'x',
                    enabled: true,
                    sort_order: '9',
                },
                row,
            ),
        ).toBe(false);
        expect(
            needsProof(
                { ...formOf(row), issuer: 'https://other.example.org/' },
                row,
            ),
        ).toBe(true);
        expect(needsProof({ ...formOf(row), mfa_trust: 'trust' }, row)).toBe(
            true,
        );
        expect(needsProof({ ...formOf(row), max_age: '900' }, row)).toBe(true);
        expect(
            needsProof(
                { ...formOf(row), auto_link_by_verified_email: false },
                row,
            ),
        ).toBe(true);
        expect(needsProof({ ...formOf(row), client_id: 'other' }, row)).toBe(
            true,
        );
    });
});
