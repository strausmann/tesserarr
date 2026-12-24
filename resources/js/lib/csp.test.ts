// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import { pageNonce } from './csp';

/** A document the way Vite prints the head of a page under the policy. */
function page(head: string): Document {
    return new DOMParser().parseFromString(
        `<!doctype html><html><head>${head}</head><body></body></html>`,
        'text/html',
    );
}

describe('pageNonce', () => {
    it('reads the nonce from the first tag of the page that carries one', () => {
        const doc = page(
            '<link rel="icon" href="/favicon.svg">' +
                '<style nonce="from-the-font-style">a{}</style>' +
                '<script type="module" src="/build/app.js" nonce="from-the-script"></script>',
        );

        expect(pageNonce(doc)).toBe('from-the-font-style');
    });

    it('finds the nonce on a script or a stylesheet link as well', () => {
        expect(
            pageNonce(
                page(
                    '<script type="module" src="/build/app.js" nonce="abc123"></script>',
                ),
            ),
        ).toBe('abc123');
        expect(
            pageNonce(
                page(
                    '<link rel="stylesheet" href="/build/app.css" nonce="def456">',
                ),
            ),
        ).toBe('def456');
    });

    it('has none when no tag names one: a test, or a page without a policy', () => {
        expect(pageNonce(page('<style>a{}</style>'))).toBeUndefined();
        expect(pageNonce(page(''))).toBeUndefined();
    });

    it('has none for an empty nonce attribute', () => {
        // What a browser keeps in the attribute once it has hidden the value.
        expect(pageNonce(page('<style nonce="">a{}</style>'))).toBeUndefined();
    });

    it('ignores a meta tag: the value is not repeated in the markup', () => {
        expect(
            pageNonce(page('<meta name="csp-nonce" content="leaked">')),
        ).toBeUndefined();
    });
});
