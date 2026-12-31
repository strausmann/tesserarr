// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The sign-in methods of the own account (task 16): what the page shows and
 * the two requests behind its buttons. The server decides; this only names
 * things for the person and builds the request bodies.
 */

export type WayIdentity = {
    id: number;
    method: string;
    name: string | null;
    linked_at: string | null;
    usable?: boolean;
    /** Switched off by a recovery (ADR-0037): never usable, listed as such. */
    off?: boolean;
};

export type WayTarget = {
    method: 'oidc' | 'plex' | 'header';
    provider: string | null;
    name: string | null;
};

export type Ways = {
    password: boolean;
    password_off?: boolean;
    /** The passkeys that can sign in; the switched-off ones are counted apart. */
    passkeys: number;
    passkeys_off?: number;
    identities: WayIdentity[];
    only: boolean;
    targets: WayTarget[];
};

type Translate = (
    key: string,
    replace?: Record<string, string | number>,
) => string;

/** The name of an identity for a row: the provider's own name, else the kind of method. */
export function identityLabel(
    identity: Pick<WayIdentity, 'method' | 'name'> & Partial<WayIdentity>,
    t: Translate,
): string {
    if (identity.name !== null && identity.name !== '') {
        return identity.name;
    }

    return identity.method === 'oidc'
        ? t('account.ways.removed_provider')
        : t(`identities.method.${identity.method}`);
}

/** The label of a connect button: "Connect with Home", "Connect with Plex". */
export function targetLabel(target: WayTarget, t: Translate): string {
    const name = target.name ?? t(`identities.method.${target.method}`);

    return t('account.ways.connect_with', { name });
}

/** The body of POST /account/identities/link for a target. */
export function linkBody(target: WayTarget): Record<string, string> {
    return target.provider === null
        ? { method: target.method }
        : { method: target.method, provider: target.provider };
}

/** Where the person goes to disconnect an identity. */
export function unlinkUrl(identity: WayIdentity): string {
    return `/account/identities/${identity.id}`;
}

/**
 * Is disconnecting this identity blocked on the page? Only when it is the
 * last usable way in: a stale entry (a provider switched off) can always go.
 * The server says the last word either way.
 */
export function disconnectBlocked(ways: Ways, identity: WayIdentity): boolean {
    return ways.only && identity.usable !== false;
}
