// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest, inlineFetch } from './app-api';
import { isThrottled, retryAfter } from './throttled';
import { appFetch } from './updates.svelte';

/**
 * The catalogue in the interface (Catalog.dc.html, task 21): one level of a
 * media share from the session API, a short cache so that a jump back to a
 * letter costs nothing, and a quiet prefetch of the letters next to the one
 * the person is on. The server decides what the account sees; nothing here
 * widens that. Every object is made by the page that uses it: there is no
 * module state, so one page never sees what another cached.
 */

export type Rule = {
    state: 'none' | 'all' | 'users' | 'partial';
    users: string[];
} | null;

export type LevelEntry = {
    name: string;
    path: string;
    visibility: 'full' | 'path';
    size_bytes: number | null;
    entry_count: number | null;
    child_folder_count: number | null;
    mtime: string | null;
    rule: Rule;
};

export type LevelPage = {
    entries: LevelEntry[];
    total: number;
    next_cursor: string | null;
    previous_cursor: string | null;
    letters: string[];
    share: { id: number; name: string };
    path: string;
};

export type LevelQuery = {
    path?: string;
    cursor?: string | null;
    sort?: 'name' | 'size' | 'mtime';
    filter?: string;
    startsWith?: string | null;
};

export const CACHE_SECONDS = 60;
export const CACHE_PER_LEVEL = 6;
export const VIEW_KEY = 'tesserarr.catalog.view';

export type View = 'list' | 'grid';

export function levelUrl(shareId: number, query: LevelQuery = {}): string {
    const params = new URLSearchParams();
    if (query.path) params.set('path', query.path);
    if (query.cursor) params.set('cursor', query.cursor);
    if (query.sort && query.sort !== 'name') params.set('sort', query.sort);
    if (query.filter) params.set('filter', query.filter);
    if (query.startsWith) params.set('starts_with', query.startsWith);
    const text = params.toString();

    return `/api/v1/app/catalog/shares/${shareId}/level${text ? `?${text}` : ''}`;
}

/** Why a level could not be loaded: the status of the answer and its code, never more. */
export class LevelError extends Error {
    constructor(
        public readonly status: number,
        public readonly code: string,
    ) {
        super(code);
    }
}

/**
 * A level answer kept for CACHE_SECONDS, at most CACHE_PER_LEVEL answers for
 * one folder of one share (letters, cursors and filters of the same level
 * compete for those places; the oldest goes first).
 */
export class LevelCache {
    private readonly items = new Map<
        string,
        { level: string; at: number; page: LevelPage }
    >();

    constructor(private readonly now: () => number = () => Date.now()) {}

    get(key: string): LevelPage | null {
        const found = this.items.get(key);
        if (!found) return null;
        if (this.now() - found.at > CACHE_SECONDS * 1000) {
            this.items.delete(key);

            return null;
        }

        return found.page;
    }

    put(level: string, key: string, page: LevelPage): void {
        this.items.delete(key);
        this.items.set(key, { level, at: this.now(), page });
        const mine = [...this.items.entries()].filter(
            ([, item]) => item.level === level,
        );
        for (const [oldKey] of mine.slice(
            0,
            Math.max(0, mine.length - CACHE_PER_LEVEL),
        )) {
            this.items.delete(oldKey);
        }
    }

    clear(): void {
        this.items.clear();
    }

    get size(): number {
        return this.items.size;
    }
}

export type Send = (
    url: string,
    method: 'GET',
    body: undefined,
    send?: typeof fetch,
) => Promise<Response>;

/** Loads levels through the cache; a signal cancels the request on a new jump. */
export class LevelLoader {
    readonly cache: LevelCache;

    constructor(
        private readonly send: (
            url: string,
            init: { signal?: AbortSignal },
        ) => Promise<Response> = (url, init) =>
            appRequest(url, 'GET', undefined, (input, options) =>
                appFetch(input, { ...options, ...init }),
            ),
        cache: LevelCache = new LevelCache(),
    ) {
        this.cache = cache;
    }

    static key(shareId: number, query: LevelQuery): string {
        return levelUrl(shareId, query);
    }

    cached(shareId: number, query: LevelQuery): LevelPage | null {
        return this.cache.get(LevelLoader.key(shareId, query));
    }

    async load(
        shareId: number,
        query: LevelQuery,
        signal?: AbortSignal,
    ): Promise<LevelPage> {
        const key = LevelLoader.key(shareId, query);
        const hit = this.cache.get(key);
        if (hit) return hit;

        const response = await this.send(key, { signal });
        if (!response.ok) {
            const body = (await response.json().catch(() => ({}))) as {
                error?: string;
            };
            throw new LevelError(response.status, body.error ?? 'failed');
        }
        const page = (await response.json()) as LevelPage;
        this.cache.put(`${shareId}|${query.path ?? ''}`, key, page);

        return page;
    }
}

/** The letters next to $current in the order the server gave them (before and after it). */
export function neighbours(
    letters: string[],
    current: string | null,
): string[] {
    if (letters.length === 0) return [];
    const index = current === null ? -1 : letters.indexOf(current);
    if (index === -1) return letters.slice(0, 1);

    return [letters[index - 1], letters[index + 1]].filter(
        (letter): letter is string => letter !== undefined,
    );
}

export type Conditions = { saveData?: boolean; hidden: boolean };

/** No quiet prefetch for a person who saves data or while the tab is hidden. */
export function mayPrefetch(conditions: Conditions): boolean {
    return !conditions.saveData && !conditions.hidden;
}

export function currentConditions(): Conditions {
    const connection = (
        navigator as Navigator & { connection?: { saveData?: boolean } }
    ).connection;

    return {
        saveData: connection?.saveData === true,
        hidden: document.visibilityState === 'hidden',
    };
}

/**
 * Prefetches one level answer at a time, when the browser is idle. A new jump
 * cancels what runs and what waits; the answer of a cancelled request is
 * dropped. Not a queue: the next call replaces everything before it.
 */
export class Prefetcher {
    private controller: AbortController | null = null;
    private timer: ReturnType<typeof setTimeout> | null = null;
    private generation = 0;

    constructor(
        private readonly loader: LevelLoader,
        private readonly conditions: () => Conditions = currentConditions,
        private readonly idle: (
            run: () => void,
        ) => ReturnType<typeof setTimeout> = (run) => setTimeout(run, 200),
    ) {}

    schedule(shareId: number, queries: LevelQuery[]): void {
        this.cancel();
        const generation = ++this.generation;
        this.timer = this.idle(
            () => void this.run(generation, shareId, queries.slice()),
        );
    }

    cancel(): void {
        this.generation++;
        if (this.timer !== null) clearTimeout(this.timer);
        this.timer = null;
        this.controller?.abort();
        this.controller = null;
    }

    private async run(
        generation: number,
        shareId: number,
        queries: LevelQuery[],
    ): Promise<void> {
        for (const query of queries) {
            if (
                generation !== this.generation ||
                !mayPrefetch(this.conditions())
            )
                return;
            if (this.loader.cached(shareId, query)) continue;
            this.controller = new AbortController();
            try {
                await this.loader.load(shareId, query, this.controller.signal);
            } catch {
                return;
            }
        }
    }
}

export function readView(storage: Pick<Storage, 'getItem'> | null): View {
    try {
        return storage?.getItem(VIEW_KEY) === 'grid' ? 'grid' : 'list';
    } catch {
        return 'list';
    }
}

export function writeView(
    storage: Pick<Storage, 'setItem'> | null,
    view: View,
): void {
    try {
        storage?.setItem(VIEW_KEY, view);
    } catch {
        // A browser that refuses storage keeps the view for this visit only.
    }
}

/** 1.2 GB, 340 MB: the size as a person reads it. */
export function formatBytes(bytes: number | null, locale: string): string {
    if (bytes === null) return '–';
    const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1000 && unit < units.length - 1) {
        value /= 1000;
        unit++;
    }

    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: unit === 0 ? 0 : 1 }).format(value)} ${units[unit]}`;
}

/** The letter of `?ab=W` in a query string: one letter or `#`, lower case; anything else is no letter. */
export function readLetter(search: string): string | null {
    const value = new URLSearchParams(search).get('ab');

    return value !== null && /^[A-Za-z#]$/.test(value)
        ? value.toLowerCase()
        : null;
}

/** The address with `ab` set to the letter, or without it; the rest of the query stays. */
export function withLetter(href: string, letter: string | null): string {
    const url = new URL(href, 'http://localhost');
    if (letter === null) url.searchParams.delete('ab');
    else url.searchParams.set('ab', letter.toUpperCase());

    return `${url.pathname}${url.search}${url.hash}`;
}

// --- Plex libraries (task 21: the catalogue groups them by server) ---------------------------------------------

export type PlexServerRef = { slug: string; name: string };

/** What the page knows of Plex before it reads any library (props of the catalogue page). */
export type PlexProp = { can_open: boolean; servers: PlexServerRef[] };

export type PlexLibrary = {
    id: string;
    title: string;
    type: string;
    web_url?: string | null;
};

export type PlexServerAnswer = {
    connection: { id: number; name: string; slug: string };
    libraries: PlexLibrary[];
    error: string | null;
};

/** A folder the search of the catalogue found (App\Catalog\CatalogHit); the size only for a folder shown in full. */
export type CatalogHit = {
    share_id: number;
    share_name: string;
    path: string;
    name: string;
    size_bytes: number | null;
};

/** The characters the server needs for a search (App\Indexing\FolderIndex::MIN_SEARCH_FRAGMENT). */
export const MIN_SEARCH = 3;

/**
 * The search behind the magnifier: folder names over every share the account sees. A failed request, a refusal and
 * an aborted request all throw, so the dialog says "failed" and never "no results"; the abort of a closing dialog
 * is dropped by the dialog itself.
 */
export async function searchCatalog(
    query: string,
    signal: AbortSignal,
    send: (url: string, init: RequestInit) => Promise<Response> = (url, init) =>
        appFetch(url, init),
): Promise<{ hits: CatalogHit[]; truncated: boolean }> {
    const response = await appRequest(
        `/api/v1/app/catalog/search?q=${encodeURIComponent(query.trim())}`,
        'GET',
        undefined,
        (input, init) => send(String(input), { ...init, signal }),
    );
    if (!response.ok) throw new LevelError(response.status, 'search_failed');
    const body = (await response.json()) as {
        hits?: CatalogHit[];
        truncated?: boolean;
    };
    if (!Array.isArray(body.hits))
        throw new LevelError(500, 'search_malformed');

    return { hits: body.hits, truncated: body.truncated === true };
}

/** The state of the read of the libraries: not asked yet, asked, answered, or no answer at all. */
export type PlexRead =
    | { state: 'idle' | 'loading' | 'failed' }
    | { state: 'throttled'; seconds: number | null }
    | { state: 'answered'; servers: PlexServerAnswer[] };

/**
 * Reads the libraries of every Plex server, grouped by server. Null when the answer was none; the wait when the
 * rate limit answered (the page says that in place, so no toast).
 */
export async function loadPlexLibraries(
    send: (url: string) => Promise<Response> = (url) =>
        appRequest(url, 'GET', undefined, inlineFetch),
): Promise<PlexServerAnswer[] | { throttled: number | null } | null> {
    try {
        const response = await send('/api/v1/app/catalog/plex-libraries');
        if (isThrottled(response.status)) {
            return { throttled: retryAfter(response.headers) };
        }
        if (!response.ok) return null;
        const body = (await response.json()) as {
            servers?: PlexServerAnswer[];
        };

        return Array.isArray(body.servers) ? body.servers : null;
    } catch {
        return null;
    }
}

/**
 * What the empty state of the catalogue may say about Plex, derived from what is known, never assumed:
 * `none` no Plex is connected, `unread` Plex is connected but this account cannot read it (say nothing about it),
 * `loading` the read is on its way, `failed` a server could not be read (or nothing answered), `connected` every
 * server answered and holds no library.
 */
export function plexEmpty(
    plex: PlexProp,
    seesAll: boolean,
    read: PlexRead,
): 'none' | 'unread' | 'loading' | 'failed' | 'connected' {
    if (plex.servers.length === 0) return 'none';
    if (!seesAll) return 'unread';
    if (read.state !== 'answered') {
        return read.state === 'failed' ? 'failed' : 'loading';
    }

    return read.servers.some((server) => server.error !== null)
        ? 'failed'
        : 'connected';
}
