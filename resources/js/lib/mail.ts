// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// The mail settings page (task 10a): what the server sends, and the small
// decisions the page takes from it.

export type MailAccount = {
    transport: 'smtp' | 'jmap' | null;
    state: 'unconfigured' | 'ready' | 'signin_pending' | 'reauth_required';
    from_address: string | null;
    from_name: string | null;
    smtp: {
        host: string | null;
        port: number | null;
        encryption: 'tls' | 'starttls' | 'auto' | null;
        username: string | null;
        password_set: boolean;
    };
    jmap: {
        session_url: string | null;
        auth: 'oauth' | 'token' | 'password' | null;
        issuer: string | null;
        expires_at: string | null;
    };
};

export type DeviceCode = {
    user_code: string;
    verification_uri: string;
    verification_uri_complete: string | null;
    expires_at: string;
    interval: number;
};

export type MailPending = {
    step: 'discovered' | 'device' | 'code' | null;
    address: string | null;
    name: string | null;
    session_url: string | null;
    /** The mark of this look-up, sent back with a sign-in or a secret: they go to the server shown, or nowhere. */
    discovery: string | null;
    source: string | null;
    methods: string[];
    issuer: string | null;
    /** The server registers clients by itself (RFC 7591); without it the device sign-in needs a client ID. */
    registers: boolean;
    device: DeviceCode | null;
};

/** What the status tag says: an account without a transport is not set up, whatever the row holds. */
export function mailState(account: MailAccount): MailAccount['state'] {
    if (account.transport === null) {
        return 'unconfigured';
    }

    return account.state;
}

/** Milliseconds until the next poll: the server's interval, at least 1 s, at most 60 s. */
export function pollDelay(device: Pick<DeviceCode, 'interval'>): number {
    const seconds = Number.isFinite(device.interval) ? device.interval : 5;

    return Math.min(60, Math.max(1, seconds)) * 1000;
}

/** The translation key that names where the session was found. */
export function sourceLabel(source: string | null): string {
    return ['pacc', 'srv', 'well-known', 'manual'].includes(source ?? '')
        ? `mail_settings.source.${source}`
        : 'mail_settings.source.manual';
}

/**
 * A link target from the mail server (the verification page of a device
 * sign-in), or null: only an absolute https URL with a host. The server
 * checks it too; the page never renders a `javascript:` or `data:` link.
 */
export function safeHttpsUrl(value: string | null | undefined): string | null {
    if (typeof value !== 'string' || value === '' || hasControlOrSpace(value)) {
        return null;
    }
    try {
        const url = new URL(value);

        return url.protocol === 'https:' &&
            url.hostname !== '' &&
            url.username === '' &&
            url.password === ''
            ? value
            : null;
    } catch {
        return null;
    }
}

/** A space or a control character anywhere (a browser would trim or skip it). */
function hasControlOrSpace(value: string): boolean {
    for (let i = 0; i < value.length; i++) {
        const code = value.charCodeAt(i);
        if (code <= 0x20 || code === 0x7f) {
            return true;
        }
    }

    return false;
}

/**
 * Whether saving needs the stored SMTP password typed again: it is kept only
 * for the same server, port and user name over an encryption that is not
 * weaker (App\Mail\MailSetup::sameSmtpTarget, which decides).
 */
export function smtpPasswordNeeded(
    stored: MailAccount['smtp'],
    form: {
        host: string;
        port: string;
        encryption: 'tls' | 'starttls' | 'auto';
        username: string;
    },
): boolean {
    if (!stored.password_set || form.username === '') {
        return false;
    }
    const strength = { auto: 0, starttls: 1, tls: 2 };

    return (
        form.host.trim().toLowerCase() !== stored.host?.toLowerCase() ||
        Number(form.port) !== stored.port ||
        form.username !== stored.username ||
        strength[form.encryption] < strength[stored.encryption ?? 'tls']
    );
}
