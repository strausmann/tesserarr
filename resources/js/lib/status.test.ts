// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import type { ConnectionRow } from './connections';
import {
    connectionCounts,
    firstFailure,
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
    shares: [],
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
    it('counts satellites as online, delayed and offline, a never-seen one among the offline', () => {
        expect(
            satelliteCounts([
                sat('online'),
                sat('stale'),
                sat('offline'),
                sat('waiting'),
                sat('online'),
            ]),
        ).toEqual({ good: 2, middle: 1, bad: 2 });
        expect(satelliteCounts([])).toEqual({ good: 0, middle: 0, bad: 0 });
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
        expect(firstFailure(rows)?.state).toBe('unauthorized');
        expect(firstFailure([conn('ok'), conn('unchecked')])).toBeNull();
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
        [500, 'failed'],
        [419, 'failed'],
    ])('reads status %i as %s', async (status, result) => {
        const send = answer(status);

        expect(await testAll(send as never)).toBe(result);
        expect(send.mock.calls[0][0]).toBe(TEST_ALL_URL);
        expect(send.mock.calls[0][1].method).toBe('POST');
    });

    it('says failed when the network is down', async () => {
        expect(
            await testAll(
                vi.fn().mockRejectedValue(new TypeError('offline')) as never,
            ),
        ).toBe('failed');
    });
});
