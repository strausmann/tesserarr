// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from './i18n';

/**
 * A request the server refuses for its size or shape (413, 415, 411, 414, and 400 `json_too_complex`). A form keeps
 * what was typed and a toast says why: Inertia would open its window with the raw answer, and a `fetch` form would ask
 * to try again. `sayRefused` covers the visits and forms of Inertia, `appFetch` calls `notifyRefused` for the rest.
 */
const REASONS: Record<number, string> = {
    411: 'request.not_accepted',
    413: 'request.too_large',
    414: 'request.address_too_long',
    415: 'request.not_accepted',
};

/** The error code of an answer, from the text Inertia holds or the parsed body of a `fetch`. */
function errorCode(body: unknown): unknown {
    try {
        const parsed: unknown =
            typeof body === 'string' ? JSON.parse(body) : body;

        return (parsed as { error?: unknown } | null)?.error;
    } catch {
        return undefined;
    }
}

/** The text key for a refusal of size or shape, or null for any other answer. */
export function refusalReason(
    status: number | undefined,
    body?: unknown,
): string | null {
    // Too many entries to read is "too much at once" as well.
    if (status === 400) {
        return errorCode(body) === 'json_too_complex'
            ? 'request.too_large'
            : null;
    }

    return REASONS[status ?? 0] ?? null;
}

function say(reason: string): void {
    toast.error(t(reason), { id: 'request-refused' });
}

/** For `appFetch`: says a refusal with the toast. The answer stays unread for the caller. */
export async function notifyRefused(response: Response): Promise<boolean> {
    const body =
        response.status === 400
            ? await response
                  .clone()
                  .json()
                  .catch(() => null)
            : null;
    const reason = refusalReason(response.status, body);
    if (reason !== null) {
        say(reason);
    }

    return reason !== null;
}

/** The part of Inertia's `router` that is used. */
export interface RefusalSource {
    on: (
        event: 'httpException',
        handler: (
            event: CustomEvent<{
                response: { status?: number; data?: unknown };
            }>,
        ) => void,
    ) => () => void;
}

/** Returns the function that stops watching. */
export function sayRefused(router: RefusalSource): () => void {
    return router.on('httpException', (event) => {
        const response = event.detail?.response;
        const reason = refusalReason(response?.status, response?.data);
        if (reason === null) {
            return;
        }
        event.preventDefault();
        say(reason);
    });
}
