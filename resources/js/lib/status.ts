// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest, inlineFetch } from './app-api';
import { isThrottled, retryAfter } from './throttled';
import type { ConnectionRow } from './connections';
import type { SatelliteState } from './satellites';

/**
 * The health of the instance as the start page and the status page show it
 * (Dashboard.dc.html, Status.dc.html). Both read the same rows from the
 * server (App\Status\StatusOverview), so there is one computation; this file
 * only counts and words them.
 */

/** A satellite as the pages list it: states and times, never a token, a root or a job. */
export type StatusSatellite = {
    id: number;
    name: string;
    state: SatelliteState;
    version: string | null;
    last_seen_at: string | null;
    /** The names of its media shares: only for an account with `shares.manage`; the key is absent otherwise. */
    shares?: string[];
};

export type Health = {
    satellites: StatusSatellite[];
    connections: ConnectionRow[];
};

/** Where a run of "Test all" is (queued or running), or null when none is. */
export type TestRun = {
    state: 'waiting' | 'running';
    total: number;
    done: number;
    current: string | null;
    /** The slugs whose test has not begun: their rows say "Pending". */
    pending: string[];
};

/** How the last run ended, for a while after it. */
export type TestResult = {
    outcome: 'done' | 'cancelled' | 'not_started';
    total: number;
    done: number;
};

export type Counts = { good: number; middle: number; bad: number };

/**
 * The three tiles of the phone start page for satellites: online, delayed, offline. A satellite that has not reported
 * yet is none of these: it is counted apart (`waiting`), and the page says so under the tiles.
 */
export function satelliteCounts(
    rows: StatusSatellite[],
): Counts & { waiting: number } {
    return {
        good: rows.filter((s) => s.state === 'online').length,
        middle: rows.filter((s) => s.state === 'stale').length,
        bad: rows.filter((s) => s.state === 'offline').length,
        waiting: rows.filter((s) => s.state === 'waiting').length,
    };
}

/** "Checking service n of total": the one being tested counts, so a run of 7 starts at 1 and ends at 7. */
export function stepOf(run: Pick<TestRun, 'done' | 'total'>): number {
    return Math.min(run.done + 1, run.total);
}

/** The tiles for connections: OK, failed (refused, unreachable, unexpected), still to be tested. */
export function connectionCounts(rows: ConnectionRow[]): Counts {
    return {
        good: rows.filter((c) => c.state === 'ok').length,
        middle: rows.filter((c) => c.state === 'unchecked').length,
        bad: rows.filter((c) => c.state !== 'ok' && c.state !== 'unchecked')
            .length,
    };
}

/** Every connection that failed its last test, in the order of the page. */
export function failures(rows: ConnectionRow[]): ConnectionRow[] {
    return rows.filter((c) => c.state !== 'ok' && c.state !== 'unchecked');
}

/**
 * Does the search text appear in what a row says of itself (its name, its kind, its line below), without regard to
 * case? The search of the status page (Status-Phone.dc.html) asks the rows that are on the page, so an account finds
 * exactly the rows it sees and nothing the server did not send.
 */
export function matchesSearch(
    query: string,
    ...parts: Array<string | null | undefined>
): boolean {
    const needle = query.trim().toLowerCase();

    return (
        needle !== '' &&
        parts
            .filter((part): part is string => Boolean(part))
            .join(' ')
            .toLowerCase()
            .includes(needle)
    );
}

export type TestAllResult =
    | 'started'
    | 'running'
    | 'nothing'
    | 'denied'
    | 'throttled'
    | 'failed';

export const TEST_ALL_URL = '/api/v1/app/connections/test-all';

/**
 * Asks the server to test every connection, one after the other, in the background. The answer comes at once:
 * 'started' (202), 'running' (409, a run is on), 'nothing' (200, no connection), 'denied' (403), 'throttled' (429,
 * the rate limit: no fault, `onWait` gets the seconds of `Retry-After` when there are any) or 'failed' (anything
 * else, no network). The page says a 429 itself, next to the button: the request does not toast it as well.
 */
export async function testAll(
    send: typeof fetch = inlineFetch,
    onWait: (seconds: number | null) => void = () => {},
): Promise<TestAllResult> {
    try {
        const response = await appRequest(
            TEST_ALL_URL,
            'POST',
            undefined,
            send,
        );
        if (isThrottled(response.status)) {
            onWait(retryAfter(response.headers));

            return 'throttled';
        }
        if (response.status === 202) {
            return 'started';
        }
        if (response.status === 409) {
            return 'running';
        }
        if (response.status === 403) {
            return 'denied';
        }
        if (response.ok) {
            return 'nothing';
        }

        return 'failed';
    } catch {
        return 'failed';
    }
}
