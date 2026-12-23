// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest } from './app-api';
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
    shares: string[];
};

export type Health = {
    satellites: StatusSatellite[];
    connections: ConnectionRow[];
};

/** Where a run of "Test all" is, or null when none runs. */
export type TestRun = { total: number; done: number; current: string | null };

export type Counts = { good: number; middle: number; bad: number };

/**
 * The three tiles of the phone start page for satellites: online, delayed, offline. A satellite that never reported is
 * not reachable either, so it counts as offline; the list below names it as waiting.
 */
export function satelliteCounts(rows: StatusSatellite[]): Counts {
    return {
        good: rows.filter((s) => s.state === 'online').length,
        middle: rows.filter((s) => s.state === 'stale').length,
        bad: rows.filter((s) => s.state === 'offline' || s.state === 'waiting')
            .length,
    };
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

/** The first connection that failed its last test, for the one error line of the phone. */
export function firstFailure(rows: ConnectionRow[]): ConnectionRow | null {
    return (
        rows.find((c) => c.state !== 'ok' && c.state !== 'unchecked') ?? null
    );
}

export type TestAllResult =
    | 'started'
    | 'running'
    | 'nothing'
    | 'denied'
    | 'failed';

export const TEST_ALL_URL = '/api/v1/app/connections/test-all';

/**
 * Asks the server to test every connection, one after the other, in the background. The answer comes at once:
 * 'started' (202), 'running' (409, a run is on), 'nothing' (200, no connection), 'denied' (403) or 'failed'
 * (anything else, no network).
 */
export async function testAll(send?: typeof fetch): Promise<TestAllResult> {
    try {
        const response = await appRequest(
            TEST_ALL_URL,
            'POST',
            undefined,
            send,
        );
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
