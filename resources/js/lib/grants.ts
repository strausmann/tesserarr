// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest } from './app-api';
import type { Rule } from './catalog';

/**
 * The rules of a media share in the interface (Shares.dc.html, task 21):
 * the list, the bulk action on the folders ticked in the level browser, the
 * removal of one rule, the folder search over a whole share and the button
 * that has a folder read again. Every call is a session API call that needs
 * grants.manage; the server answers with a stable code, never a message of
 * its own, and the page puts a sentence of the language file to it.
 */

export type Audience = { kind: 'all' } | { kind: 'user'; id: number };
export type BulkAction = 'grant' | 'revoke';

export type RuleRow = {
    id: number;
    path: string;
    audience: 'all' | 'user';
    username: string | null;
    created_by: string | null;
    created_at: string | null;
};

export type RulePage = {
    rules: RuleRow[];
    total: number;
    next: [string, number] | null;
};
export type SearchHit = {
    path: string;
    name: string;
    size_bytes: number | null;
    rule: Rule;
};

export const MAX_PATHS = 500;

/** A refused call: the status and the code of the answer ('failed' when there was none). */
export class GrantError extends Error {
    constructor(
        public readonly status: number,
        public readonly code: string,
    ) {
        super(code);
    }
}

async function codeOf(response: Response): Promise<GrantError> {
    const body = (await response.json().catch(() => ({}))) as {
        error?: string;
        message?: string;
    };

    return new GrantError(
        response.status,
        body.error ?? (response.status === 422 ? 'invalid' : 'failed'),
    );
}

export function bulkBody(
    paths: string[],
    action: BulkAction,
    audience: Audience,
) {
    return {
        paths,
        action,
        audience: audience.kind,
        ...(audience.kind === 'user' ? { user_id: audience.id } : {}),
    };
}

export async function bulkGrant(
    shareId: number,
    paths: string[],
    action: BulkAction,
    audience: Audience,
    send?: typeof fetch,
): Promise<{ changed: number; unchanged: number }> {
    if (paths.length === 0 || paths.length > MAX_PATHS) {
        throw new GrantError(
            422,
            paths.length === 0 ? 'no_paths' : 'too_many_paths',
        );
    }
    const response = await appRequest(
        `/api/v1/app/shares/${shareId}/grants/bulk`,
        'POST',
        bulkBody(paths, action, audience),
        send,
    );
    if (!response.ok) throw await codeOf(response);

    return (await response.json()) as { changed: number; unchanged: number };
}

export async function listRules(
    shareId: number,
    after: [string, number] | null = null,
    send?: typeof fetch,
): Promise<RulePage> {
    const query = after
        ? `?after_path=${encodeURIComponent(after[0])}&after_id=${after[1]}`
        : '';
    const response = await appRequest(
        `/api/v1/app/shares/${shareId}/grants${query}`,
        'GET',
        undefined,
        send,
    );
    if (!response.ok) throw await codeOf(response);

    return (await response.json()) as RulePage;
}

export async function removeRule(
    id: number,
    send?: typeof fetch,
): Promise<void> {
    const response = await appRequest(
        `/api/v1/app/grants/${id}`,
        'DELETE',
        undefined,
        send,
    );
    if (!response.ok) throw await codeOf(response);
}

/** Has a folder read again in the background: 'queued', or 'running' when a scan holds the share already. */
export async function rescan(
    shareId: number,
    path: string,
    send?: typeof fetch,
): Promise<'queued' | 'running'> {
    const response = await appRequest(
        `/api/v1/app/shares/${shareId}/rescan`,
        'POST',
        { path },
        send,
    );
    if (response.status === 409) return 'running';
    if (!response.ok) throw await codeOf(response);

    return 'queued';
}

export async function searchFolders(
    shareId: number,
    text: string,
    signal?: AbortSignal,
): Promise<SearchHit[]> {
    const response = await appRequest(
        `/api/v1/app/shares/${shareId}/folders/search?q=${encodeURIComponent(text)}`,
        'GET',
        undefined,
        (input, init) => fetch(input, { ...init, signal }),
    );
    if (!response.ok) throw await codeOf(response);

    return ((await response.json()) as { hits: SearchHit[] }).hits;
}

/** The selection of ticked folders: toggling and "all visible", never more than MAX_PATHS. */
export class Selection {
    private readonly chosen = new Set<string>();

    get paths(): string[] {
        return [...this.chosen];
    }

    get size(): number {
        return this.chosen.size;
    }

    has(path: string): boolean {
        return this.chosen.has(path);
    }

    toggle(path: string): boolean {
        if (this.chosen.delete(path)) return true;
        if (this.chosen.size >= MAX_PATHS) return false;
        this.chosen.add(path);

        return true;
    }

    /** Ticks every path in $visible (up to the limit) or, when all are ticked already, none of them. */
    toggleAll(visible: string[]): void {
        if (visible.length > 0 && visible.every((p) => this.chosen.has(p))) {
            for (const path of visible) this.chosen.delete(path);

            return;
        }
        for (const path of visible) {
            if (this.chosen.size >= MAX_PATHS) return;
            this.chosen.add(path);
        }
    }

    allOf(visible: string[]): boolean {
        return visible.length > 0 && visible.every((p) => this.chosen.has(p));
    }

    clear(): void {
        this.chosen.clear();
    }
}

/** The words of the state of the rules on a folder: the key of the language file and its parameter. */
export function ruleState(rule: Rule): { key: string; users: string } {
    if (rule === null) return { key: 'grants.state.unknown', users: '' };
    const users = rule.users.join(', ');

    return { key: `grants.state.${rule.state}`, users };
}

const KNOWN_CODES = [
    'no_paths',
    'too_many_paths',
    'invalid_path',
    'unknown_path',
    'unknown_user',
    'fragment_too_short',
    'forbidden',
    'scan_running',
];

/** The key of the language file for the code of a refusal; a code the page does not know says "failed". */
export function errorKey(code: string): string {
    return `grants.error.${KNOWN_CODES.includes(code) ? code : 'failed'}`;
}
