// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import { serverWords } from './server-words';

const words = (key: string) => key;

describe('the words for a refusal that is not about a field', () => {
    it.each([403, 409, 422])(
        'are the server’s own where the application wrote them (%s)',
        (status) => {
            expect(serverWords(status, 'Not this way.', words)).toBe(
                'Not this way.',
            );
        },
    );

    it.each([
        ['This action is unauthorized.'],
        ['owner_lacks_permission'],
        ['Request failed with status 403'],
        [''],
        [undefined],
    ])('are left to the caller for %s', (message) => {
        expect(serverWords(403, message, words)).toBe('');
    });

    it.each([
        [419, 'CSRF token mismatch.', 'request.expired'],
        [401, 'Unauthenticated.', 'request.expired'],
        [500, 'Server Error', 'request.failed'],
        [404, 'Not Found', 'request.failed'],
        [405, 'The POST method is not supported.', 'request.failed'],
    ])('are ours for a %s', (status, message, key) => {
        expect(serverWords(status, message, words)).toBe(key);
    });
});
