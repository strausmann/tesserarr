// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    DEFAULT_SORT,
    formatChanged,
    formatCount,
    nextSort,
    searchQuery,
    sortRows,
    sumRows,
    visibleRows,
    type ShareRow,
} from './shares';

function share(id: number, over: Partial<ShareRow> = {}): ShareRow {
    return {
        id,
        name: `Share ${id}`,
        content_kind: 'other',
        folder_count: 0,
        total_size_bytes: 0,
        scope: 'everyone',
        new_since_last_visit: 0,
        last_changed_at: null,
        quality: null,
        ...over,
    };
}

const names = (rows: ShareRow[]) => rows.map((r) => r.name);

describe('sortRows', () => {
    const rows = [
        share(1, {
            name: 'Series',
            folder_count: 12,
            total_size_bytes: 500,
            new_since_last_visit: 0,
            last_changed_at: '2026-12-01T10:00:00+00:00',
        }),
        share(2, {
            name: 'movies',
            folder_count: 40,
            total_size_bytes: 9000,
            new_since_last_visit: 3,
            last_changed_at: '2026-12-10T10:00:00+00:00',
        }),
        share(3, {
            name: 'Music',
            folder_count: 7,
            total_size_bytes: 20,
            new_since_last_visit: 3,
            last_changed_at: null,
        }),
    ];

    it('sorts by name without regard to case, A first', () => {
        expect(names(sortRows(rows, DEFAULT_SORT, 'en'))).toEqual([
            'movies',
            'Music',
            'Series',
        ]);
    });

    it('sorts a figure from the biggest and turns around on the second press', () => {
        const size = nextSort(DEFAULT_SORT, 'size');
        expect(size).toEqual({ key: 'size', direction: 'desc' });
        expect(names(sortRows(rows, size, 'en'))).toEqual([
            'movies',
            'Series',
            'Music',
        ]);
        expect(names(sortRows(rows, nextSort(size, 'size'), 'en'))).toEqual([
            'Music',
            'Series',
            'movies',
        ]);
        expect(
            names(sortRows(rows, { key: 'count', direction: 'desc' }, 'en')),
        ).toEqual(['movies', 'Series', 'Music']);
    });

    it('keeps a tie in the order of the names, whichever way the figure goes', () => {
        const tie = { key: 'new', direction: 'desc' } as const;
        expect(names(sortRows(rows, tie, 'en'))).toEqual([
            'movies',
            'Music',
            'Series',
        ]);
        expect(
            names(sortRows(rows, { key: 'new', direction: 'asc' }, 'en')),
        ).toEqual(['Series', 'movies', 'Music']);
    });

    it('puts a share that was never read last when the newest change comes first, and first the other way', () => {
        expect(
            names(sortRows(rows, { key: 'changed', direction: 'desc' }, 'en')),
        ).toEqual(['movies', 'Series', 'Music']);
        expect(
            names(sortRows(rows, { key: 'changed', direction: 'asc' }, 'en')),
        ).toEqual(['Music', 'Series', 'movies']);
    });

    it('does not turn the NaN of two unread shares into a random order', () => {
        const two = [share(2, { name: 'B' }), share(1, { name: 'A' })];
        expect(
            names(sortRows(two, { key: 'changed', direction: 'desc' }, 'en')),
        ).toEqual(['A', 'B']);
    });

    it('sorts numbers inside names as numbers and by the rules of the language', () => {
        const many = [
            share(1, { name: 'Serie 10' }),
            share(2, { name: 'Serie 9' }),
            share(3, { name: 'Äpfel' }),
            share(4, { name: 'Zebra' }),
        ];
        expect(names(sortRows(many, DEFAULT_SORT, 'de'))).toEqual([
            'Äpfel',
            'Serie 9',
            'Serie 10',
            'Zebra',
        ]);
    });

    it('does not change the list it is given', () => {
        const before = names(rows);
        sortRows(rows, { key: 'size', direction: 'desc' }, 'en');
        expect(names(rows)).toEqual(before);
    });

    it('starts every other column in its own way and keeps the direction of the name on a second press only', () => {
        expect(nextSort(DEFAULT_SORT, 'name')).toEqual({
            key: 'name',
            direction: 'desc',
        });
        expect(nextSort({ key: 'size', direction: 'asc' }, 'name')).toEqual({
            key: 'name',
            direction: 'asc',
        });
        expect(nextSort(DEFAULT_SORT, 'changed')).toEqual({
            key: 'changed',
            direction: 'desc',
        });
    });
});

describe('visibleRows', () => {
    const rows = [share(1), share(2), share(3)];

    it('shows everything while there is no search', () => {
        expect(visibleRows(rows, null)).toHaveLength(3);
    });

    it('keeps the shares the server matched and nothing else, with their figures unchanged', () => {
        const matched = visibleRows(
            [share(1, { new_since_last_visit: 4 }), share(2)],
            [1],
        );
        expect(matched.map((r) => r.id)).toEqual([1]);
        expect(matched[0].new_since_last_visit).toBe(4);
    });

    it('shows nothing for a search nothing matched, which is not the same as no search', () => {
        expect(visibleRows(rows, [])).toEqual([]);
    });
});

describe('sumRows', () => {
    it('adds folders, sizes and new folders over the rows shown', () => {
        const rows = [
            share(1, {
                folder_count: 5,
                total_size_bytes: 1000,
                new_since_last_visit: 2,
            }),
            share(2, {
                folder_count: 3,
                total_size_bytes: 500,
                new_since_last_visit: 0,
            }),
        ];
        expect(sumRows(rows)).toEqual({
            folder_count: 8,
            total_size_bytes: 1500,
            new_since_last_visit: 2,
        });
    });

    it('sums nothing to zeros and does not break on very large sizes', () => {
        expect(sumRows([])).toEqual({
            folder_count: 0,
            total_size_bytes: 0,
            new_since_last_visit: 0,
        });
        const huge = [
            share(1, { total_size_bytes: 4_000_000_000_000_000 }),
            share(2, { total_size_bytes: 4_000_000_000_000_000 }),
        ];
        expect(sumRows(huge).total_size_bytes).toBe(8_000_000_000_000_000);
    });
});

describe('formatCount', () => {
    it('writes 10,000 folders in the number format of the language', () => {
        expect(formatCount(10_000, 'en')).toBe('10,000');
        expect(formatCount(10_000, 'de')).toBe('10.000');
        expect(formatCount(0, 'de')).toBe('0');
    });
});

describe('formatChanged', () => {
    const now = new Date(2026, 11, 15, 12, 0, 0);

    it('says today and yesterday in words', () => {
        expect(
            formatChanged(
                new Date(2026, 11, 15, 8, 0, 0).toISOString(),
                now,
                'en',
            ),
        ).toBe('today');
        expect(
            formatChanged(
                new Date(2026, 11, 14, 23, 0, 0).toISOString(),
                now,
                'en',
            ),
        ).toBe('yesterday');
        expect(
            formatChanged(
                new Date(2026, 11, 14, 23, 0, 0).toISOString(),
                now,
                'de',
            ),
        ).toBe('gestern');
    });

    it('counts days, weeks, months and years in the language', () => {
        expect(
            formatChanged(new Date(2026, 11, 12).toISOString(), now, 'en'),
        ).toBe('3 days ago');
        expect(
            formatChanged(new Date(2026, 10, 24).toISOString(), now, 'en'),
        ).toBe('3 weeks ago');
        expect(
            formatChanged(new Date(2026, 8, 1).toISOString(), now, 'de'),
        ).toBe('vor 3 Monaten');
        expect(
            formatChanged(new Date(2023, 11, 1).toISOString(), now, 'en'),
        ).toBe('3 years ago');
    });

    it('gives nothing for no time or one that cannot be read, so no wrong date is shown', () => {
        expect(formatChanged(null, now, 'en')).toBeNull();
        expect(formatChanged('not a time', now, 'en')).toBeNull();
    });

    it('counts a time in the future as today', () => {
        expect(
            formatChanged(new Date(2026, 11, 20).toISOString(), now, 'en'),
        ).toBe('today');
    });
});

describe('searchQuery', () => {
    it('trims and takes nothing for an empty or blank text', () => {
        expect(searchQuery('  dark  ')).toBe('dark');
        expect(searchQuery('')).toBeNull();
        expect(searchQuery('   ')).toBeNull();
    });
});
