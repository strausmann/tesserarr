// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest, xsrfToken } from './app-api';
import { appFetch } from './updates.svelte';

/**
 * `ui.collapsed`: which sections the user collapsed, kept on the server per
 * user so it holds on every device (App\Http\Controllers\Ui\
 * CollapsedSectionController). The page gets the stored map as the Inertia
 * prop `ui.collapsed`; a section without a stored value uses the default of
 * its page.
 */
export const COLLAPSED_URL = '/api/v1/app/me/ui/collapsed';

/** The stored state of a section, or its default when nothing is stored. */
export function isCollapsed(
    stored: Record<string, boolean> | undefined,
    key: string,
    fallback: boolean,
): boolean {
    const value = stored?.[key];

    return typeof value === 'boolean' ? value : fallback;
}

// Kept here for the callers that import it from this module.
export { xsrfToken };

/**
 * Stores the state of one section. Resolves true when the server took it,
 * false when it refused or could not be reached; the caller keeps showing
 * what the user chose either way, and the next page load shows what is
 * stored. `keepalive` is for the page being left (reload, closed tab, an
 * external link, the back/forward cache): the request outlives the page.
 */
export async function saveCollapsed(
    key: string,
    collapsed: boolean,
    send: typeof fetch = (input, init) => appFetch(input, init),
    keepalive = false,
): Promise<boolean> {
    try {
        const response = await appRequest(
            COLLAPSED_URL,
            'PUT',
            { section: key, collapsed },
            send,
            // The page is being left (pagehide): the browser finishes the request after it is gone.
            keepalive ? { keepalive: true } : {},
        );

        return response.ok;
    } catch {
        return false;
    }
}

/** How long a toggle waits for the next one before it is stored. */
export const COLLAPSED_SAVE_DELAY_MS = 300;

/**
 * Sends only the last of quick changes, and one request at a time: a change
 * that comes while a request is on its way is sent after it. So two requests
 * can never arrive in the wrong order and leave the server with a state the
 * user no longer sees. `flush` sends a waiting change at once; it is called
 * when the section goes away (Inertia navigation, a normal request) and, with
 * `keepalive`, when the page is hidden (`pagehide`: reload, closed tab, an
 * external link, the back/forward cache); from then on `send` gets `true` as
 * its second argument, to make the request outlive the page. A request that
 * is still on its way is not overtaken, so a change made within its round
 * trip is sent when it ends; if the page is gone by then, that change is lost
 * and the stored state is the older, never a mix-up of the two.
 */
export function latestWins<T>(
    send: (value: T, keepalive?: boolean) => Promise<unknown>,
    delay: number,
): { set: (value: T) => void; flush: (keepalive?: boolean) => void } {
    let wanted: { value: T } | null = null;
    let sending = false;
    let leaving = false;
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function drain(): Promise<void> {
        if (sending) {
            return;
        }
        sending = true;
        while (wanted) {
            const { value } = wanted;
            wanted = null;
            // Once the page is hidden, what is sent must outlive it.
            await (leaving ? send(value, true) : send(value)).catch(
                () => undefined,
            );
        }
        sending = false;
    }

    return {
        set(value: T) {
            wanted = { value };
            clearTimeout(timer);
            timer = setTimeout(() => void drain(), delay);
        },
        flush(keepalive = false) {
            clearTimeout(timer);
            if (keepalive) {
                leaving = true;
            }
            // A request on its way is never overtaken: the server stores what
            // arrives last, so a second request sent beside it could be
            // overwritten by the older one. The waiting change follows it.
            void drain();
        },
    };
}
