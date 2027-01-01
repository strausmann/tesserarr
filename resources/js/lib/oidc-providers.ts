// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The OIDC providers of the sign-in settings (task 13): what the page gets
 * (App\Http\Controllers\Admin\OidcProviderController::listing) and the form
 * it sends back. The client secret never comes to the page; an empty
 * secret field on update keeps the stored one.
 */
export type MfaTrust = 'require_own' | 'trust' | 'trust_if_proven';

export const MFA_TRUSTS: readonly MfaTrust[] = [
    'require_own',
    'trust',
    'trust_if_proven',
];

export type OidcProviderRow = {
    id: number;
    slug: string;
    display_name: string;
    issuer: string;
    client_id: string;
    has_secret: boolean;
    scopes: string;
    enabled: boolean;
    mfa_trust: MfaTrust;
    max_age: number;
    sort_order: number;
    auto_link_by_verified_email: boolean;
    /** The address of the uploaded logo on this server, or null. */
    logo: string | null;
    users: number;
    callback_url: string;
    /** Which stored state this row shows; a change sends it back. */
    version: string;
};

export type OidcProviderForm = {
    slug: string;
    display_name: string;
    issuer: string;
    client_id: string;
    client_secret: string;
    scopes: string;
    enabled: boolean;
    mfa_trust: MfaTrust;
    max_age: string;
    sort_order: string;
    auto_link_by_verified_email: boolean;
};

export function emptyForm(nextOrder = 0): OidcProviderForm {
    return {
        slug: '',
        display_name: '',
        issuer: '',
        client_id: '',
        client_secret: '',
        scopes: 'openid email profile',
        enabled: true,
        mfa_trust: 'require_own',
        max_age: '300',
        sort_order: String(nextOrder),
        auto_link_by_verified_email: false,
    };
}

/** The form of an existing provider: everything but the secret, which stays empty (kept). */
export function formOf(row: OidcProviderRow): OidcProviderForm {
    return {
        slug: row.slug,
        display_name: row.display_name,
        issuer: row.issuer,
        client_id: row.client_id,
        client_secret: '',
        scopes: row.scopes,
        enabled: row.enabled,
        mfa_trust: row.mfa_trust,
        max_age: String(row.max_age),
        sort_order: String(row.sort_order),
        auto_link_by_verified_email: row.auto_link_by_verified_email,
    };
}

/** What the server takes: numbers as numbers. */
export function payload(
    form: OidcProviderForm,
): Record<string, string | number | boolean> {
    return {
        ...form,
        max_age: Number.parseInt(form.max_age, 10),
        sort_order: Number.parseInt(form.sort_order, 10),
    };
}

/** A short form of the issuer for the list: host, an ellipsis, the last path segment. */
export function shortIssuer(issuer: string): string {
    try {
        const url = new URL(issuer);
        const parts = url.pathname.split('/').filter((p) => p !== '');
        if (parts.length <= 1) {
            return url.host + url.pathname;
        }

        return `${url.host}/…/${parts[parts.length - 1]}${url.pathname.endsWith('/') ? '/' : ''}`;
    } catch {
        return issuer;
    }
}

/** A slug suggested from a display name (lower case, a-z0-9 and dashes). */
export function slugFrom(name: string): string {
    return name
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 63);
}

/** The images the logo field takes (OidcProviderLogos): PNG, JPEG, WebP; never SVG. */
export const LOGO_TYPES = 'image/png,image/jpeg,image/webp';

/** The settings whose change needs a fresh second factor (OidcProviderController::SECURITY_FIELDS). */
export const SECURITY_FIELDS = [
    'issuer',
    'client_id',
    'mfa_trust',
    'max_age',
    'auto_link_by_verified_email',
] as const;

/** Whether saving $form changes a security setting of $row (or adds a provider). */
export function needsProof(
    form: OidcProviderForm,
    row: OidcProviderRow | null,
): boolean {
    if (row === null) {
        return true;
    }
    const before = formOf(row);

    return SECURITY_FIELDS.some((field) => form[field] !== before[field]);
}

/**
 * Whether the client secret must be typed: for a new provider, and when the
 * issuer changes (a stored secret is not sent to another issuer).
 */
export function secretNeeded(
    form: OidcProviderForm,
    row: OidcProviderRow | null,
): boolean {
    return row === null || form.issuer !== row.issuer;
}

/** Whether the provider shows what `sent` asked for, as the server stores it; the secret cannot be seen. */
export function isStored(
    sent: OidcProviderForm,
    after: OidcProviderRow,
): boolean {
    const is = formOf(after);
    const wanted: OidcProviderForm = {
        ...sent,
        client_secret: '',
        scopes: sent.scopes.trim() || emptyForm().scopes,
        max_age: String(Number.parseInt(sent.max_age, 10)),
        sort_order: String(Number.parseInt(sent.sort_order, 10)),
    };

    return (Object.keys(is) as (keyof OidcProviderForm)[]).every((key) => {
        const value = wanted[key];

        // Every text arrives trimmed.
        return (typeof value === 'string' ? value.trim() : value) === is[key];
    });
}

/**
 * Moves the fields of a form that nobody typed in since `sent` to the state the provider has now. With `before`
 * (a change that did not send the form) a field must also still show that state: what was typed stays.
 */
export function carryOver(
    form: OidcProviderForm,
    sent: OidcProviderForm,
    after: OidcProviderRow,
    before: OidcProviderRow | null = null,
): void {
    const is = formOf(after);
    const was = before && formOf(before);
    for (const key of Object.keys(is) as (keyof OidcProviderForm)[]) {
        if (form[key] === sent[key] && (!was || sent[key] === was[key])) {
            Object.assign(form, { [key]: is[key] });
        }
    }
}
