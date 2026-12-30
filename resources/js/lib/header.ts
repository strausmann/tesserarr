// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Sign-in behind a forward-auth proxy (task 15). The proxy has signed the
 * person in already; "Continue with your portal sign-in" only goes to the
 * entry, where the server reads the headers. With an invitation the button
 * first hands the token over in a POST body (never in the address), and the
 * server sends the browser on to the entry.
 */
type Poster = {
    post: (
        url: string,
        data: Record<string, string>,
        options: { preserveScroll: boolean; onFinish: () => void },
    ) => void;
};

export const HEADER_ENTER_URL = '/auth/header';
export const HEADER_INVITATION_URL = '/auth/header/invitation';

export function handOverInvitation(
    router: Poster,
    token: string,
    done: () => void,
    acknowledged: boolean = false,
): void {
    router.post(
        HEADER_INVITATION_URL,
        acknowledged ? { token, second_factor_acknowledged: '1' } : { token },
        { preserveScroll: true, onFinish: done },
    );
}

/** What the settings page gets (HeaderSettingsController::state). */
export type HeaderSettings = {
    enabled: boolean;
    mfa_trust: string;
    options: string[];
    configured: boolean;
    portal: string;
    subject_header: string;
    name_header: string | null;
    email_header: string | null;
    secret_header: string;
    proxies: string[];
    stable: boolean;
};

/**
 * Switching the method on and any change of its trust need a fresh second
 * factor (the server checks the same rule); switching it off does not.
 */
export function headerNeedsProof(
    before: HeaderSettings,
    next: { enabled: boolean; mfa_trust: string },
): boolean {
    return (
        (next.enabled && !before.enabled) || next.mfa_trust !== before.mfa_trust
    );
}
