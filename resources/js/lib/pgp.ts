// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// The PGP key section of "My account" (task 10a). The server checks the key;
// the page only keeps the save button off for text that cannot be one.

const BEGIN = '-----BEGIN PGP PUBLIC KEY BLOCK-----';
const END = '-----END PGP PUBLIC KEY BLOCK-----';

/** One public key block, in order, without a private key in it. */
export function looksLikePublicKey(text: string): boolean {
    const trimmed = text.trim();
    const begin = trimmed.indexOf(BEGIN);

    return (
        begin === 0 &&
        trimmed.indexOf(END) > begin &&
        !trimmed.includes('PRIVATE KEY') &&
        trimmed.split(BEGIN).length === 2
    );
}

/** A fingerprint in groups of four, as mail programs show it. */
export function fingerprintGroups(fingerprint: string): string {
    return (
        fingerprint
            .replace(/[^0-9A-Fa-f]/g, '')
            .toUpperCase()
            .match(/.{1,4}/g) ?? []
    ).join(' ');
}
