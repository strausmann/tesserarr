// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest } from './app-api';

/**
 * Connections in the interface (Connections.dc.html, Connection-Edit.dc.html,
 * Status.dc.html). The pages read their data from Inertia props; testing a
 * connection and signing a Plex one in go through the session API. No key and
 * no Plex token is ever in a prop or an answer: the page only knows whether
 * there is a key.
 */

export type Kind = 'plex' | 'sonarr' | 'radarr' | 'prowlarr' | 'syncthing';

export type ConnectionState =
    | 'ok'
    | 'unauthorized'
    | 'unreachable'
    | 'unexpected'
    | 'unchecked';

export type ConnectionRow = {
    slug: string;
    name: string;
    kind: Kind;
    state: ConnectionState;
    version: string | null;
    latency_ms: number | null;
    error_class: string | null;
    reauth_required: boolean;
    checked_at: string | null;
    via_satellite: string | null;
    /** Where to open the service (task 22c); null without an address or without the right to see it. */
    open_url?: string | null;
};

export type ConnectionDetail = ConnectionRow & {
    base_url: string;
    has_key: boolean;
    key_set_at: string | null;
    via_satellite_id: number | null;
    external_url?: string | null;
};

export type TestAnswer = {
    state: ConnectionState;
    version: string | null;
    latency_ms: number | null;
    error_class: string | null;
    reauth_required: boolean;
    checked_at: string | null;
};

export const KINDS: Kind[] = [
    'plex',
    'sonarr',
    'radarr',
    'prowlarr',
    'syncthing',
];

/** The shape that goes with a state (never colour alone): the same ones the satellites use. */
export function shapeOf(
    state: ConnectionState,
): 'ok' | 'warn' | 'bad' | 'none' {
    return {
        ok: 'ok',
        unauthorized: 'bad',
        unreachable: 'bad',
        unexpected: 'warn',
        unchecked: 'none',
    }[state] as 'ok' | 'warn' | 'bad' | 'none';
}

/** A slug suggested from a name: lower case, letters and digits, single hyphens. */
export function slugFrom(name: string): string {
    return name
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60);
}

/** The key of the lang file that says what a failed test means. */
export function errorKey(row: {
    state: ConnectionState;
    error_class: string | null;
    reauth_required: boolean;
}): string {
    if (row.reauth_required) {
        return 'connections.error.reauth_required';
    }

    return `connections.error.${row.error_class ?? row.state}`;
}

const base = (slug: string) =>
    `/api/v1/app/connections/${encodeURIComponent(slug)}`;

/**
 * Tests the stored connection. Null when the answer was none (signed out, network), 'throttled' at the rate limit
 * (the toast says so, lib/throttled.ts: the page reports no fault).
 */
export async function testConnection(
    slug: string,
    send?: typeof fetch,
): Promise<TestAnswer | null | 'throttled'> {
    try {
        const response = await appRequest(
            `${base(slug)}/test`,
            'POST',
            undefined,
            send,
        );
        if (response.status === 429) {
            return 'throttled';
        }

        return response.ok ? ((await response.json()) as TestAnswer) : null;
    } catch {
        return null;
    }
}

export type FolderState =
    | 'idle'
    | 'scanning'
    | 'syncing'
    | 'waiting'
    | 'error'
    | 'paused'
    | 'unknown';

export type FolderRow = {
    id: string;
    label: string;
    type: 'sendreceive' | 'sendonly' | 'receiveonly' | 'receiveencrypted';
    paused: boolean;
    state: FolderState;
    /** An error state or items that failed to sync: what "Only with problems" keeps. */
    problem: boolean;
    need_bytes: number | null;
    pull_errors: number | null;
};

export type FoldersAnswer =
    | {
          ok: true;
          folders: FolderRow[];
          partial: boolean;
          truncated: boolean;
          skipped?: number;
      }
    | { ok: false; error_class: string }
    | { pending: true };

/**
 * The folders of a Syncthing connection, read-only, as its own request (the page never waits for the instance).
 * Null when no answer came (signed out, network), 'throttled' at the rate limit.
 */
export async function loadFolders(
    slug: string,
    send?: typeof fetch,
): Promise<FoldersAnswer | null | 'throttled'> {
    try {
        const response = await appRequest(
            `${base(slug)}/folders`,
            'GET',
            undefined,
            send,
        );
        if (response.status === 429) {
            return 'throttled';
        }

        return response.ok ? ((await response.json()) as FoldersAnswer) : null;
    } catch {
        return null;
    }
}

/** The shape of a folder state (never colour alone). */
export function folderShape(
    state: FolderState,
): 'ok' | 'warn' | 'bad' | 'none' {
    return {
        idle: 'ok',
        scanning: 'none',
        syncing: 'none',
        waiting: 'none',
        paused: 'none',
        unknown: 'warn',
        error: 'bad',
    }[state] as 'ok' | 'warn' | 'bad' | 'none';
}

export type DraftValues = {
    kind: Kind;
    slug: string | null;
    base_url: string;
    api_key: string | null;
    via_satellite_id: number | null;
};

/**
 * Tests values that are not stored yet (the form, as typed); nothing is written. Without a typed key the server
 * uses the stored key of `slug`, for the address it was stored for only. Null when the answer was none.
 */
export async function testDraft(
    values: DraftValues,
    send?: typeof fetch,
): Promise<TestAnswer | null | 'throttled'> {
    try {
        const response = await appRequest(
            '/api/v1/app/connections/test',
            'POST',
            values,
            send,
        );
        if (response.status === 429) {
            return 'throttled';
        }

        return response.ok ? ((await response.json()) as TestAnswer) : null;
    } catch {
        return null;
    }
}

export type PlexPin = { pin_id: number; auth_url: string; expires_in: number };

/** Asks plex.tv for a PIN. Null when plex.tv could not be reached, 'throttled' at the rate limit of this instance. */
export async function startPlexLink(
    slug: string,
    send?: typeof fetch,
): Promise<PlexPin | null | 'throttled'> {
    try {
        const response = await appRequest(
            `${base(slug)}/plex/pin`,
            'POST',
            undefined,
            send,
        );
        if (response.status === 429) {
            return 'throttled';
        }

        return response.ok ? ((await response.json()) as PlexPin) : null;
    } catch {
        return null;
    }
}

export type PlexPoll =
    | { linked: false }
    | ({ linked: true } & TestAnswer)
    | 'refused'
    | 'wrong_server'
    | 'not_owned'
    | 'throttled'
    | 'failed';

/** One look at whether the person approved the PIN. */
export async function pollPlexLink(
    slug: string,
    pin: number,
    send?: typeof fetch,
): Promise<PlexPoll> {
    try {
        const response = await appRequest(
            `${base(slug)}/plex/pin/${pin}/poll`,
            'POST',
            undefined,
            send,
        );
        if (response.status === 429) {
            // The look is allowed again soon: the caller looks again, later (it is not the end of the sign-in).
            return 'throttled';
        }
        if (response.status === 409) {
            return 'refused';
        }
        if (response.status === 422) {
            // Why the address was refused: not listed for the server in the account, or a server shared by another account.
            const reason = (
                (await response.json().catch(() => null)) as {
                    error?: string;
                } | null
            )?.error;

            return reason === 'server_not_owned'
                ? 'not_owned'
                : reason === 'server_not_in_account'
                  ? 'wrong_server'
                  : 'failed';
        }

        return response.ok ? ((await response.json()) as PlexPoll) : 'failed';
    } catch {
        return 'failed';
    }
}
