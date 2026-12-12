// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import {
    InvalidDomainError,
    NotSupportedError,
    PasskeyExistsError,
    ServerError,
    UserCancelledError,
} from '@laravel/passkeys';
import { describe, expect, it } from 'vitest';
import { explainPasskeyError, hostMatches } from './passkeys';

const lines: Record<string, string> = {
    'passkeys.rp_mismatch': 'Passkeys only work on :rp_id.',
    'passkeys.cancelled': 'Cancelled.',
    'passkeys.exists': 'Exists.',
    'passkeys.unsupported': 'Unsupported.',
    'passkeys.invalid': 'Invalid.',
};
const translate = (key: string, params: Record<string, string> = {}) =>
    (lines[key] ?? key).replace(
        /:([a-z_]+)/g,
        (whole, name: string) => params[name] ?? whole,
    );

describe('explainPasskeyError', () => {
    it('explains a relying-party mismatch', () => {
        // The library's own error, and the browser's SecurityError as its cause or on its own.
        const browser = Object.assign(
            new Error(
                'The relying party ID is not a registrable domain suffix',
            ),
            { name: 'SecurityError' },
        );

        for (const error of [
            new InvalidDomainError('192.0.2.5'),
            browser,
            Object.assign(new Error('x'), { cause: browser }),
        ]) {
            expect(
                explainPasskeyError(error, 'tesserarr.example.org', translate),
            ).toEqual({
                code: 'rp_mismatch',
                message: 'Passkeys only work on tesserarr.example.org.',
            });
        }
    });

    it('tells cancelled, existing and unsupported apart', () => {
        expect(
            explainPasskeyError(new UserCancelledError(), 'x', translate).code,
        ).toBe('cancelled');
        expect(
            explainPasskeyError(
                Object.assign(new Error('n'), { name: 'NotAllowedError' }),
                'x',
                translate,
            ).code,
        ).toBe('cancelled');
        expect(
            explainPasskeyError(new PasskeyExistsError(), 'x', translate).code,
        ).toBe('exists');
        expect(
            explainPasskeyError(new NotSupportedError(), 'x', translate).code,
        ).toBe('unsupported');
    });

    it('shows the server’s message and falls back to a general one', () => {
        expect(
            explainPasskeyError(
                new ServerError('The passkey could not be verified.', 422),
                'x',
                translate,
            ),
        ).toEqual({
            code: 'failed',
            message: 'The passkey could not be verified.',
        });
        expect(explainPasskeyError('weird', 'x', translate)).toEqual({
            code: 'failed',
            message: 'Invalid.',
        });
    });
});

describe('hostMatches', () => {
    it('accepts the relying party and its subdomains only', () => {
        expect(hostMatches('example.org', 'example.org')).toBe(true);
        expect(hostMatches('example.org', 'tesserarr.example.org')).toBe(true);
        expect(hostMatches('example.org', 'badexample.org')).toBe(false);
        expect(hostMatches('example.org', '192.0.2.5')).toBe(false);
    });
});
