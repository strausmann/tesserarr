// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import { checkKeys, countStates, type CheckRow } from './selftest';

const row = (
    id: string,
    status: CheckRow['status'],
    code = 'ok',
): CheckRow => ({ id, status, code, params: {} });

describe('countStates', () => {
    it('counts the checks in each state', () => {
        expect(
            countStates([
                row('a', 'ok'),
                row('b', 'ok'),
                row('c', 'warn', 'sync'),
                row('d', 'fail', 'stale'),
            ]),
        ).toEqual({ ok: 2, warn: 1, fail: 1 });
    });

    it('counts nothing for no checks', () => {
        expect(countStates([])).toEqual({ ok: 0, warn: 0, fail: 0 });
    });
});

describe('checkKeys', () => {
    it('names the title of the check and the sentence for what was found', () => {
        expect(checkKeys(row('scheduler', 'fail', 'stale'))).toEqual({
            title: 'selftest.scheduler.title',
            message: 'selftest.scheduler.stale',
        });
    });
});
