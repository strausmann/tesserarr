// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import type { ConnectionRow } from './connections';
import {
    connectionCounts,
    failures,
    matchesSearch,
    stepOf,
    satelliteCounts,
    testAll,
    TEST_ALL_URL,
    type StatusSatellite,
} from './status';

const sat = (state: StatusSatellite['state']): StatusSatellite => ({
    id: 1,
    name: 'K',
    state,
    version: null,
    last_seen_at: null,
});
const conn = (state: ConnectionRow['state']): ConnectionRow => ({
    slug: state,
    name: state,
    kind: 'sonarr',
    state,
    version: null,
    latency_ms: null,
    error_class: null,
    reauth_required: false,
    checked_at: null,
    via_satellite: null,
});

describe('the counts of the phone start page', () => {
    it('counts satellites as online, delayed and offline, and a never-seen one apart', () => {
        expect(
            satelliteCounts([
                sat('online'),
                sat('stale'),
                sat('offline'),
                sat('waiting'),
                sat('online'),
            ]),
        ).toEqual({ good: 2, middle: 1, bad: 1, waiting: 1 });
        expect(satelliteCounts([])).toEqual({
            good: 0,
            middle: 0,
            bad: 0,
            waiting: 0,
        });
    });

    it('counts connections as OK, failed and not yet tested', () => {
        const rows = [
            conn('ok'),
            conn('unauthorized'),
            conn('unreachable'),
            conn('unexpected'),
            conn('unchecked'),
        ];

        expect(connectionCounts(rows)).toEqual({ good: 1, middle: 1, bad: 3 });
        expect(failures(rows).map((c) => c.state)).toEqual([
            'unauthorized',
            'unreachable',
            'unexpected',
        ]);
        expect(failures([conn('ok'), conn('unchecked')])).toEqual([]);
    });

    it('counts the service being tested, from the first to the last', () => {
        expect(stepOf({ done: 0, total: 7 })).toBe(1);
        expect(stepOf({ done: 6, total: 7 })).toBe(7);
        expect(stepOf({ done: 7, total: 7 })).toBe(7);
    });
});

describe('testAll', () => {
    const answer = (status: number) =>
        vi.fn().mockResolvedValue(new Response('{}', { status }));

    it.each([
        [202, 'started'],
        [409, 'running'],
        [403, 'denied'],
        [200, 'nothing'],
        [429, 'throttled'],
        [500, 'failed'],
        [419, 'failed'],
    ])('reads status %i as %s', async (status, result) => {
        const send = answer(status);

        expect(await testAll(send as never)).toBe(result);
        expect(send.mock.calls[0][0]).toBe(TEST_ALL_URL);
        expect(send.mock.calls[0][1].method).toBe('POST');
    });

    it('hands the wait of a 429 on, from Retry-After, and nothing for another answer', async () => {
        const waits: (number | null)[] = [];
        const limited = vi.fn().mockResolvedValue(
            new Response('{}', {
                status: 429,
                headers: { 'Retry-After': '42' },
            }),
        );

        expect(await testAll(limited as never, (s) => waits.push(s))).toBe(
            'throttled',
        );
        expect(await testAll(answer(429) as never, (s) => waits.push(s))).toBe(
            'throttled',
        );
        expect(await testAll(answer(409) as never, (s) => waits.push(s))).toBe(
            'running',
        );

        expect(waits).toEqual([42, null]);
    });

    it('says failed when the network is down', async () => {
        expect(
            await testAll(
                vi.fn().mockRejectedValue(new TypeError('offline')) as never,
            ),
        ).toBe('failed');
    });
});

describe('matchesSearch', () => {
    it('finds a part of the name, the kind or the line, without regard to case', () => {
        expect(matchesSearch('SON', 'Sonarr HD', 'Sonarr', '4.0.11')).toBe(
            true,
        );
        expect(
            matchesSearch(
                'keller',
                'Syncthing',
                'Syncthing',
                'über Satellit Keller',
            ),
        ).toBe(true);
        expect(matchesSearch(' 4.0 ', 'Sonarr HD', 'Sonarr', '4.0.11')).toBe(
            true,
        );
    });

    it('finds nothing for another word, an empty text or a text of spaces', () => {
        expect(matchesSearch('radarr', 'Sonarr HD', 'Sonarr', null)).toBe(
            false,
        );
        expect(matchesSearch('', 'Sonarr HD')).toBe(false);
        expect(matchesSearch('   ', 'Sonarr HD')).toBe(false);
    });

    it('does not find a word across the join of two fields', () => {
        // "hd son" would match "HD" + "Sonarr" joined by a space: the join is a space on purpose, so a query with
        // a space matches only text that really has one.
        expect(matchesSearch('hdson', 'Sonarr HD', 'Sonarr')).toBe(false);
    });
});
