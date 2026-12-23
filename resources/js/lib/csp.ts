// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The nonce of the Content Security Policy of this page (ADR-0023), for the
 * one thing the page itself writes into the document: a style element. Inertia
 * draws its progress bar with one, and a style element without the nonce is
 * refused (style-src names the nonce and nothing else inline).
 *
 * The browser hides the value of a `nonce` attribute from `getAttribute` (a
 * script cannot read it out of the markup), but the `nonce` property of an
 * element that carries it still returns it. The tags Vite prints carry it, so
 * the first of them is the source; the `<meta property="csp-nonce" nonce="...">` of the page (for Vite's own run-time
 * styles) carries it the same way, in the `nonce` attribute only and never in a `content` attribute.
 *
 * `undefined` when the page names no nonce (a test, or a page without a policy).
 */
export function pageNonce(root: Document = document): string | undefined {
    const carrier = root.querySelector<HTMLElement>(
        'script[nonce], link[nonce], style[nonce]',
    );
    // The attribute as a second source for an environment that does not hide it (jsdom).
    const nonce = carrier?.nonce || carrier?.getAttribute('nonce');

    return nonce ? nonce : undefined;
}
