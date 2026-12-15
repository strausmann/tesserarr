// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// The self-test page (task 23): the shape of what the server sends and the few
// things the page works out from it.

export type CheckStatus = 'ok' | 'warn' | 'fail';

export type CheckRow = {
    id: string;
    status: CheckStatus;
    code: string;
    params: Record<string, string | number>;
};

export type SelfTestCounts = Record<CheckStatus, number>;

/** How many checks are in each state. */
export function countStates(checks: CheckRow[]): SelfTestCounts {
    const counts: SelfTestCounts = { ok: 0, warn: 0, fail: 0 };
    for (const check of checks) {
        counts[check.status] += 1;
    }
    return counts;
}

/** The translation keys of one row: the title of the check, and what was found. */
export function checkKeys(check: CheckRow): { title: string; message: string } {
    return {
        title: `selftest.${check.id}.title`,
        message: `selftest.${check.id}.${check.code}`,
    };
}
