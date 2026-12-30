// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Sign-in with Plex (task 14). The button posts to the start route; the
 * server asks plex.tv for a PIN and answers an Inertia visit with
 * Inertia::location, so the browser leaves for the approval page of Plex.
 * With an invitation token, the sign-in redeems it.
 */
type Poster = {
    post: (
        url: string,
        data: Record<string, string>,
        options: { preserveScroll: boolean; onFinish: () => void },
    ) => void;
};

export const PLEX_START_URL = '/auth/plex/start';

export function startPlex(
    router: Poster,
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
    router.post(PLEX_START_URL, data, { preserveScroll: true, onFinish: done });
}

/** What the settings page gets (PlexSettingsController::state). */
export type PlexSettings = {
    enabled: boolean;
    mfa_trust: string;
    options: string[];
};

/**
 * Switching Plex on and any change of its trust need a fresh second factor
 * (the server checks the same rule); switching it off does not.
 */
export function plexNeedsProof(
    before: PlexSettings,
    next: { enabled: boolean; mfa_trust: string },
): boolean {
    return (
        (next.enabled && !before.enabled) || next.mfa_trust !== before.mfa_trust
    );
}
