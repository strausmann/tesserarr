// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from './i18n';

/** The statuses whose message the application words itself: a refusal it makes, a conflict, a rejected input. */
const WORDED = new Set([403, 409, 422]);

/** What the framework and the passkey client say in English, and a bare reason code: none of it is for a person. */
const NOT_WORDS =
    /^(This action is unauthorized\.|Request failed with status \d+|[a-z0-9_]+)?$/;

/**
 * The words for a refusal of a JSON answer that is not about a field: the server's own where the application wrote
 * them, ours for a page that has expired or a fault, never "CSRF token mismatch.", "Server Error" or the like. '' for a
 * refusal of the application without words: the caller says what did not work.
 */
export function serverWords(
    status: number,
    message: unknown,
    translate: (key: string) => string = t,
): string {
    // The page has outlived its session (419), or nobody is signed in any more (401).
    if (status === 419 || status === 401) {
        return translate('request.expired');
    }
    if (!WORDED.has(status)) {
        return translate('request.failed');
    }

    return typeof message === 'string' && !NOT_WORDS.test(message)
        ? message
        : '';
}
