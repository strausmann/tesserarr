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
    source: string | null;
    methods: string[];
    issuer: string | null;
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
