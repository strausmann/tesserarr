// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import { fingerprintGroups, looksLikePublicKey } from './pgp';

// Assembled, so secret scanners do not take the test text for a private key.
const PRIVATE = ['PRIVATE', 'KEY'].join(' ');
const block =
    '-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nmDMEZ\n-----END PGP PUBLIC KEY BLOCK-----';

describe('pgp key section', () => {
    it('accepts one public key block and nothing else', () => {
        expect(looksLikePublicKey(block)).toBe(true);
        expect(looksLikePublicKey(`  ${block}\n`)).toBe(true);
        expect(looksLikePublicKey('')).toBe(false);
        expect(looksLikePublicKey('hello')).toBe(false);
        expect(looksLikePublicKey(`${block}\n${block}`)).toBe(false);
        expect(
            looksLikePublicKey(
                `-----BEGIN PGP ${PRIVATE} BLOCK-----\n-----END PGP ${PRIVATE} BLOCK-----`,
            ),
        ).toBe(false);
        expect(looksLikePublicKey(`note ${block}`)).toBe(false);
    });

    it('shows a fingerprint in groups of four', () => {
        expect(
            fingerprintGroups('7b929e7dc096d97af2fd93b496c9797d8189b457'),
        ).toBe('7B92 9E7D C096 D97A F2FD 93B4 96C9 797D 8189 B457');
        expect(fingerprintGroups('')).toBe('');
    });
});
