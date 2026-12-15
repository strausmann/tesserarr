// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The friend's list of shares (task 21a, pages/Shares.svelte): sorting, the
 * sum line, the search and the writing of times. All of it works on the rows
 * the server cut to what the grant gate shows the account; nothing here knows
 * a folder.
 */
export type ShareKind = 'movies' | 'series' | 'music' | 'other';

export type ShareScope = 'everyone' | 'only_you';

export type ShareRow = {
    id: number;
    name: string;
    content_kind: ShareKind;
    folder_count: number;
    total_size_bytes: number;
    scope: ShareScope;
    new_since_last_visit: number;
    last_changed_at: string | null;
    /** Always null in 0.1.0: no reliable source before the Plex assignment (0.2.0). */
    quality: null;
    /** Plex Web (app.plex.tv), for a share made from a Plex library; null otherwise. Never an address of the server. */
    plex_url?: string | null;
};

export type SortKey = 'name' | 'size' | 'count' | 'new' | 'changed';

export type Direction = 'asc' | 'desc';

export type Sort = { key: SortKey; direction: Direction };

export const SORT_KEYS: readonly SortKey[] = [
    'name',
    'size',
    'count',
    'new',
    'changed',
];

export const DEFAULT_SORT: Sort = { key: 'name', direction: 'asc' };

/** The way a column starts: names from A, the figures from the biggest. */
const FIRST_DIRECTION: Record<SortKey, Direction> = {
    name: 'asc',
    size: 'desc',
    count: 'desc',
    new: 'desc',
    changed: 'desc',
};

/** What a press on the button of `key` does: another column starts in its own way, the same one turns around. */
export function nextSort(current: Sort, key: SortKey): Sort {
    if (current.key !== key) {
        return { key, direction: FIRST_DIRECTION[key] };
    }

    return { key, direction: current.direction === 'asc' ? 'desc' : 'asc' };
}

function timeOf(row: ShareRow): number {
    if (row.last_changed_at === null) {
        return Number.NEGATIVE_INFINITY;
    }
    const time = Date.parse(row.last_changed_at);

    return Number.isNaN(time) ? Number.NEGATIVE_INFINITY : time;
}

function compareNames(a: ShareRow, b: ShareRow, locale: string): number {
    return a.name.localeCompare(b.name, locale, {
        numeric: true,
        sensitivity: 'base',
    });
}

/**
 * The rows in the order of `sort`; a tie falls back to the name and then the
 * id, so the order is the same on every load. A share with no time (nothing
 * read yet) is the oldest in either direction of "changed".
 */
export function sortRows(
    rows: readonly ShareRow[],
    sort: Sort,
    locale: string,
): ShareRow[] {
    const sign = sort.direction === 'asc' ? 1 : -1;
    const value = (row: ShareRow): number | null => {
        switch (sort.key) {
            case 'size':
                return row.total_size_bytes;
            case 'count':
                return row.folder_count;
            case 'new':
                return row.new_since_last_visit;
            case 'changed':
                return timeOf(row);
            default:
                return null;
        }
    };

    return [...rows].sort((a, b) => {
        const left = value(a);
        const right = value(b);
        if (left !== null && right !== null && left !== right) {
            // Not a subtraction: -Infinity minus -Infinity is NaN.
            return (left < right ? -1 : 1) * sign;
        }

        return (
            compareNames(a, b, locale) * (sort.key === 'name' ? sign : 1) ||
            a.id - b.id
        );
    });
}

/**
 * The rows a search keeps. `matches` is the answer of the server (the ids of
 * the shares whose name or shared top level folders match), null while there
 * is no search. The figures of a row never change with the search.
 */
export function visibleRows(
    rows: readonly ShareRow[],
    matches: readonly number[] | null,
): ShareRow[] {
    if (matches === null) {
        return [...rows];
    }
    const keep = new Set(matches);

    return rows.filter((row) => keep.has(row.id));
}

export type Totals = {
    folder_count: number;
    total_size_bytes: number;
    new_since_last_visit: number;
};

/** The line above the list: the sums over the rows that are shown. */
export function sumRows(rows: readonly ShareRow[]): Totals {
    return rows.reduce<Totals>(
        (sum, row) => ({
            folder_count: sum.folder_count + row.folder_count,
            total_size_bytes: sum.total_size_bytes + row.total_size_bytes,
            new_since_last_visit:
                sum.new_since_last_visit + row.new_since_last_visit,
        }),
        { folder_count: 0, total_size_bytes: 0, new_since_last_visit: 0 },
    );
}

/** A count in the number format of the language ("10.000" in German), 0 stays 0. */
export function formatCount(count: number, locale: string): string {
    return new Intl.NumberFormat(locale).format(count);
}

const DAY = 86_400_000;

/**
 * When something changed, as people say it: "today", "yesterday", "3 days
 * ago", then weeks, months, years. null (nothing read yet) and a time that
 * cannot be read give null, so the caller says "not read yet" instead of a
 * wrong date. A time in the future (a clock that is ahead) counts as today.
 */
export function formatChanged(
    iso: string | null,
    now: Date,
    locale: string,
): string | null {
    if (iso === null) {
        return null;
    }
    const then = Date.parse(iso);
    if (Number.isNaN(then)) {
        return null;
    }
    const days = Math.floor(
        (startOfDay(now) - startOfDay(new Date(then))) / DAY,
    );
    const rtf = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    if (days <= 0) {
        return rtf.format(0, 'day');
    }
    if (days < 14) {
        return rtf.format(-days, 'day');
    }
    if (days < 60) {
        return rtf.format(-Math.floor(days / 7), 'week');
    }
    if (days < 730) {
        return rtf.format(-Math.floor(days / 30), 'month');
    }

    return rtf.format(-Math.floor(days / 365), 'year');
}

function startOfDay(date: Date): number {
    return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());
}

/** The address of the search: `q` for the server, the text as the person typed it, trimmed; empty is no search. */
export function searchQuery(text: string): string | null {
    const trimmed = text.trim();

    return trimmed === '' ? null : trimmed;
}
