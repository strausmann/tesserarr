// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * A request sent in the background with the cookie of a session that has just ended or got a new id is answered with
 * 409 before anything runs (App\Session\BackgroundRequest). The browser holds the newer cookie, or is about to, so
 * the request is sent once more. This is done where requests leave: `fetch` (the session API, broadcasting/auth, the
 * passkey client) and Inertia's HTTP client (reloads and polls). A second refusal goes to the caller: a reload
 * drops it without a word, an action says that nothing happened.
 */
import type { HttpClient } from '@inertiajs/core';
import { toast } from 'svelte-sonner';
import { t } from './i18n';

const HEADER = 'x-tesserarr-session';

/** The longest wait for the answer that brings the new cookie. */
export const COOKIE_WAIT_MS = 2000;

export function isReplaced(
    status: number | undefined,
    header: string | null | undefined,
): boolean {
    return status === 409 && header === 'replaced';
}

/** An answer of `fetch`. */
export function isReplacedAnswer(response: Response): boolean {
    return isReplaced(response.status, response.headers?.get(HEADER));
}

/** An answer as Inertia holds it (headers with lower-case names). */
export function isReplacedInertia(response: unknown): boolean {
    const { status, headers } = (response ?? {}) as {
        status?: number;
        headers?: Record<string, string>;
    };

    return isReplaced(status, headers?.[HEADER]);
}

function token(): string {
    const found = document.cookie
        .split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='));

    return found ? decodeURIComponent(found.slice('XSRF-TOKEN='.length)) : '';
}

/**
 * Waits until the token cookie is another one than the request carried, which is when the new session cookie has
 * arrived too, or for a short while: a change of the id alone keeps the token.
 */
async function newerCookie(sent: string): Promise<void> {
    const until = Date.now() + COOKIE_WAIT_MS;
    while (token() === sent && Date.now() < until) {
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
}

/** `init` with the token the browser holds now. */
function withCurrentToken(
    init: RequestInit | undefined,
): RequestInit | undefined {
    const headers = new Headers(init?.headers);
    if (!headers.has('X-XSRF-TOKEN')) {
        return init;
    }
    headers.set('X-XSRF-TOKEN', token());

    return { ...init, headers };
}

/** `send` (the browser's fetch), repeating a refused request once. */
export function retryingFetch(send: typeof fetch): typeof fetch {
    return async (input, init) => {
        const sent = token();
        const first = await send(input, init);
        if (!isReplacedAnswer(first)) {
            return first;
        }
        await newerCookie(sent);

        return send(input, withCurrentToken(init));
    };
}

/** The same for Inertia's client, which reads the token cookie itself. Only reads are repeated. */
export function retryingClient(client: HttpClient): HttpClient {
    return {
        async request(config) {
            const sent = token();
            try {
                return await client.request(config);
            } catch (error) {
                const { response } = error as { response?: unknown };
                if (
                    config.method.toLowerCase() !== 'get' ||
                    !isReplacedInertia(response)
                ) {
                    throw error;
                }
                await newerCookie(sent);

                return client.request(config);
            }
        },
    };
}

/** The part of Inertia's `router` that `watchReplaced` uses. */
export interface ReplacedSource {
    on: (
        event: 'httpException',
        handler: (event: CustomEvent<{ response: unknown }>) => void,
    ) => () => void;
}

/** A reload refused twice is dropped: no error window, the page stays as it is. */
export function watchReplaced(router: ReplacedSource): () => void {
    return router.on('httpException', (event) => {
        if (isReplacedInertia(event.detail?.response)) {
            event.preventDefault();
        }
    });
}

/** An action that was refused twice: what was typed stays, and this says that nothing happened. */
export function notifyReplaced(): void {
    toast.error(t('session.replaced'), { id: 'session-replaced' });
}
