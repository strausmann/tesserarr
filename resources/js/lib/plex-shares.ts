// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest } from './app-api';

/**
 * Media shares from the libraries of a Plex server (MediaShare-FromPlex.dc.html, task 22b). The page asks the
 * server for everything that is decided: the folder here that belongs to a Plex folder, its state and the state
 * of its name. Nothing here translates a path or applies a rule; the debounced `checkRows` shows what the
 * server says.
 */

export type FolderState =
    | 'readable'
    | 'unreadable'
    | 'invalid'
    | 'unmapped'
    | 'already_share'
    | 'overlaps_share'
    | 'duplicate_in_request'
    | 'forbidden_root'
    | 'outside_allowed_roots';

export type NameState = 'ok' | 'taken' | 'invalid' | 'duplicate_in_request';

export type Kind = 'movies' | 'series' | 'music' | 'other';

export type Source = 'stored' | 'identity' | 'manual' | 'none';

export type Pair = { from: string; to: string };

export type ServerFolder = {
    plex_path: string;
    local_path: string | null;
    source: Source;
    state: FolderState;
    suggested_name: string;
    name_state: NameState;
    existing_share: string | null;
};

export type ServerLibrary = {
    key: string;
    title: string;
    type: string;
    suggested_kind: Kind;
    folders: ServerFolder[];
};

export type ServerProposal = {
    connection: { id: number; slug: string; name: string };
    libraries: ServerLibrary[];
    error: string | null;
    prefixes: { id: number; from: string; to: string }[];
};

export type CheckedRow = {
    local_path: string | null;
    source: Source;
    state: FolderState;
    name_state: NameState;
    existing_share: string | null;
    pair: Pair | null;
};

/** The debounce of the check while a path is typed (the route is limited for it: 180 calls a minute). */
export const CHECK_DELAY_MS = 400;

/** The most rows one import creates, and the most one check reads. */
export const MAX_IMPORT_ROWS = 50;
export const MAX_CHECK_ROWS = 100;

/** A state the row cannot be created in. `overlaps_share` is a warning and still allowed. */
export function blocks(state: FolderState): boolean {
    return state !== 'readable' && state !== 'overlaps_share';
}

/**
 * A row that cannot be ticked at all: nothing to create (already a share). An invalid row stays editable: its local
 * path may be the reason, and the field that fixes it must not be switched off.
 */
export function locked(state: FolderState): boolean {
    return state === 'already_share';
}

/** The tone and the sign of a state (never colour alone). */
export const STATE_TONE: Record<FolderState, 'ok' | 'bad' | 'warn' | 'none'> = {
    readable: 'ok',
    unreadable: 'bad',
    invalid: 'bad',
    unmapped: 'none',
    already_share: 'none',
    overlaps_share: 'warn',
    duplicate_in_request: 'warn',
    forbidden_root: 'bad',
    outside_allowed_roots: 'bad',
};

/** The two texts for a server that cannot be read: only a lapsed sign-in is told apart. */
export function errorKind(error: string): 'reauth' | 'unreachable' {
    return error === 'reauth_required' ? 'reauth' : 'unreachable';
}

async function answer<T>(response: Response): Promise<T> {
    if (!response.ok) {
        throw Object.assign(new Error(`status ${response.status}`), {
            status: response.status,
        });
    }

    return (await response.json()) as T;
}

const base = (slug: string) =>
    `/api/v1/app/media-shares/plex/${encodeURIComponent(slug)}`;

export async function fetchProposal(slug: string): Promise<ServerProposal> {
    return answer(await appRequest(base(slug), 'GET'));
}

export type CheckRequestRow = {
    plex_path: string;
    local_path: string | null;
    name: string | null;
    /** Only the ticked rows count for "twice in the list": an unticked row never makes a ticked one a duplicate. */
    selected: boolean;
};

export async function checkRows(
    slug: string,
    rows: CheckRequestRow[],
    draft: Pair[],
): Promise<CheckedRow[]> {
    const body = await answer<{ rows: CheckedRow[] }>(
        await appRequest(`${base(slug)}/check`, 'POST', { rows, draft }),
    );

    return body.rows;
}

export type ImportRequestRow = {
    section_key: string;
    plex_path: string;
    local_path: string;
    name: string;
    kind: Kind;
};

export type ImportResult =
    | { ok: true; created: number; redirect: string | null }
    | {
          ok: false;
          reason: string;
          rows: Record<string, { state: FolderState; name_state: NameState }>;
      };

export async function importRows(
    slug: string,
    rows: ImportRequestRow[],
    remember: boolean,
    returnTo: string | null,
): Promise<ImportResult> {
    const response = await appRequest(`${base(slug)}/import`, 'POST', {
        rows,
        remember,
        ...(returnTo ? { return: returnTo } : {}),
    });
    if (response.status === 422) {
        const body = (await response.json()) as {
            reason?: string;
            rows?: Record<
                string,
                { state: FolderState; name_state: NameState }
            >;
        };

        return {
            ok: false,
            reason: body.reason ?? 'rows',
            rows: body.rows ?? {},
        };
    }
    const body = await answer<{ created: number; redirect: string | null }>(
        response,
    );

    return { ok: true, created: body.created, redirect: body.redirect };
}

export async function forgetPair(
    slug: string,
    id: number,
): Promise<ServerProposal['prefixes']> {
    const body = await answer<{ prefixes: ServerProposal['prefixes'] }>(
        await appRequest(`${base(slug)}/prefixes/${id}`, 'DELETE'),
    );

    return body.prefixes;
}

/** One row of the page: a folder of a Plex library, the folder here and the name and kind of the share it would become. */
export type RowModel = {
    id: string;
    slug: string;
    sectionKey: string;
    libraryTitle: string;
    plexPath: string;
    local: string;
    /** The person typed in the field: from then on the text is sent, not worked out again by the server. */
    touched: boolean;
    /** The person ticked the row or typed into it at least once; unlike `touched` this never goes back. */
    worked: boolean;
    source: Source;
    state: FolderState;
    existing: string | null;
    name: string;
    nameState: NameState;
    kind: Kind;
    selected: boolean;
    pair: Pair | null;
    pairAccepted: boolean;
    checking: boolean;
};

/** A ticked row that still needs a correction: its folder or its name cannot be created as it is. */
export function needsFix(row: RowModel): boolean {
    return row.selected && (blocks(row.state) || row.nameState !== 'ok');
}

/** The rows of the server's answer, none of them ticked. */
export function rowsOf(
    proposal: ServerProposal,
): { key: string; title: string; type: string; rows: RowModel[] }[] {
    return proposal.libraries.map((library) => ({
        key: library.key,
        title: library.title,
        type: library.type,
        rows: library.folders.map((folder, index) => ({
            id: `${proposal.connection.slug}:${library.key}:${index}`,
            slug: proposal.connection.slug,
            sectionKey: library.key,
            libraryTitle: library.title,
            plexPath: folder.plex_path,
            local: folder.local_path ?? '',
            touched: false,
            worked: false,
            source: folder.source,
            state: folder.state,
            existing: folder.existing_share,
            name: folder.suggested_name,
            nameState: folder.name_state,
            kind: library.suggested_kind,
            selected: false,
            pair: null,
            pairAccepted: true,
            checking: false,
        })),
    }));
}
