// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Sign-in with an OIDC provider (task 13). The button of a provider posts
 * to its start route; the server answers an Inertia visit with
 * Inertia::location, so the browser leaves for the provider. With an
 * invitation token, the sign-in redeems it.
 */
export type OidcButton = { slug: string; name: string; logo: string | null };

type Poster = {
    post: (
        url: string,
        data: Record<string, string>,
        options: { preserveScroll: boolean; onFinish: () => void },
    ) => void;
};

/** The start address of a provider; the slug is checked against its pattern. */
export function oidcStartUrl(slug: string): string {
    if (!/^[a-z0-9][a-z0-9-]{0,62}$/.test(slug)) {
        throw new Error('invalid provider');
    }

    return `/auth/oidc/${slug}/start`;
}

export function startOidc(
    router: Poster,
    slug: string,
    token: string | null,
    done: () => void,
    acknowledged: boolean = false,
): void {
    const data: Record<string, string> =
        token === null || token === ''
            ? { intent: 'sign_in' }
            : { intent: 'redeem', token };
    if (acknowledged) {
        data.second_factor_acknowledged = '1';
    }
    router.post(oidcStartUrl(slug), data, {
        preserveScroll: true,
        onFinish: done,
    });
}
