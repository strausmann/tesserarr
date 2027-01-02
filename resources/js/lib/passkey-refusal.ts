// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The passkey client keeps the message of a refusal, not which input it is about. Runs `ceremony` and notes the
 * `errors` of a 422 it gets on the way, so that no second request (and no second use of the rate limit) is needed.
 */
export async function noteFieldErrors<T>(
    ceremony: () => Promise<T>,
    noted: (errors: Record<string, string[]>) => void,
): Promise<T> {
    const through = globalThis.fetch;
    const listening: typeof fetch = async (input, init) => {
        const response = await through(input, init);
        if (response.status === 422) {
            const body = (await response
                .clone()
                .json()
                .catch(() => null)) as {
                errors?: Record<string, string[]>;
            } | null;
            noted(body?.errors ?? {});
        }

        return response;
    };
    globalThis.fetch = listening;
    try {
        return await ceremony();
    } finally {
        if (globalThis.fetch === listening) {
            globalThis.fetch = through;
        }
    }
}
