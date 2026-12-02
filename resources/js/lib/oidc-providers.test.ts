// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    emptyForm,
    formOf,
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
    logo_url: null,
    users: 4,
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
            logo_url: '',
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
