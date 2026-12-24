// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { page, router, usePoll } from '@inertiajs/svelte';
import {
    configureEcho,
    echoIsConfigured,
    useConnectionStatus,
    useEcho,
} from '@laravel/echo-svelte';
import { APP_HEADER, xsrfToken } from './app-api';

/**
 * Live updates (task 22): a page listens on a private channel of Reverb and
 * reloads what the announcement names; while there is no connection it asks
 * the server every 30 seconds instead.
 *
 * The WebSocket opens on the host the page was opened under, at /app, which the
 * web server forwards to Reverb (docker/Caddyfile): one public address, one
 * tunnel target. The only key in the page is the app key of Reverb
 * (shared prop `live`), which is public by design; the secret stays on the
 * server. A channel is private: the browser asks /broadcasting/auth with the
 * session, and the answer depends on the account's permission.
 *
 * Without a `live` prop (Reverb not set up) there is no socket and the page
 * polls from the start. The announcements carry ids and states only; the page
 * reloads the props it shows (`LIVE_POLL_ONLY`), so what it displays is what
 * the server lists, never what travelled.
 */

/** What the poll and the reload after a reconnect fetch: the props the live pages show. */
export const LIVE_POLL_ONLY = ['satellites', 'connections'];
export const POLL_INTERVAL_MS = 30000;

/**
 * While connected the page still asks once a minute: a heartbeat that changes no state is announced to nobody, but
 * moves "last seen", the version and the capabilities of a satellite.
 */
export const LIVE_REFRESH_MS = 60000;

/** How long a page that has just connected waits, quiet, before it asks once for what it missed while subscribing. */
export const LIVE_CATCHUP_MS = 3000;

export type LiveStatus =
    | 'connected'
    | 'connecting'
    | 'reconnecting'
    | 'disconnected'
    | 'failed'
    | 'unavailable';

/** Without a connection the page asks for itself. "connecting" is the first try: it waits for the answer. */
export function needsPolling(status: LiveStatus): boolean {
    return (
        status === 'reconnecting' ||
        status === 'disconnected' ||
        status === 'failed' ||
        status === 'unavailable'
    );
}

type Where = { hostname: string; port: string; protocol: string };

/**
 * The Echo options for the Reverb behind this host. `headersProvider` is asked
 * at every signature, so a CSRF token that changed with the session is read
 * fresh (App\Http\Middleware: the web group checks X-XSRF-TOKEN).
 */
export function echoOptions(
    live: { key: string },
    where: Where = window.location,
): Record<string, unknown> {
    const secure = where.protocol === 'https:';
    const port = Number(where.port) || (secure ? 443 : 80);

    return {
        broadcaster: 'reverb',
        key: live.key,
        wsHost: where.hostname,
        wsPort: port,
        wssPort: port,
        forceTLS: secure,
        enabledTransports: ['ws', 'wss'],
        channelAuthorization: {
            endpoint: '/broadcasting/auth',
            transport: 'ajax',
            headersProvider: () => {
                const token = xsrfToken();

                return {
                    ...APP_HEADER,
                    ...(token ? { 'X-XSRF-TOKEN': token } : {}),
                };
            },
        },
    };
}

function liveConfig(): { key: string } | null {
    const live = (page.props as { live?: { key?: string } | null }).live;

    return live && typeof live.key === 'string' && live.key !== ''
        ? { key: live.key }
        : null;
}

/**
 * Listens on `private-<channel>` for `event` and keeps a poll ready for the
 * time there is no connection. Call it while a component initialises.
 *
 * `status()` is what the connection is now; `unavailable` when the server
 * offers none.
 */
export function useLive<T>(
    channel: string,
    event: string | string[],
    onEvent: (payload: T) => void,
    only: string[] = LIVE_POLL_ONLY,
): { status: () => LiveStatus } {
    const poll = usePoll(POLL_INTERVAL_MS, { only }, { autoStart: false });
    const config = liveConfig();

    if (config === null) {
        poll.start();

        return { status: () => 'unavailable' };
    }

    if (!echoIsConfigured()) {
        configureEcho(echoOptions(config) as never);
    }

    // Whether a message has come in since the page opened: then the page was refreshed by it anyway.
    let heard = false;
    useEcho<T>(channel, event as never, (payload: T) => {
        heard = true;
        onEvent(payload);
    });
    const status = useConnectionStatus();

    let waitingSince: number | null = null;
    let everConnected = false;
    $effect(() => {
        const now = status() as LiveStatus;
        if (needsPolling(now)) {
            waitingSince ??= Date.now();
            poll.start();

            return;
        }
        poll.stop();
        if (now === 'connected') {
            // What was announced while the socket was down is lost: fetch it once. Also when the very first
            // connection failed and a later one worked, if the page waited long enough to have missed something
            // (a poll interval): the socket of a page that has just opened is often "unavailable" for a moment
            // before it connects, and the page was loaded a moment ago. A reload then would only be aborted
            // when the page is left right away.
            let reloaded = false;
            if (
                waitingSince !== null &&
                (everConnected || Date.now() - waitingSince >= POLL_INTERVAL_MS)
            ) {
                router.reload({ only });
                reloaded = true;
            }
            const first = !everConnected;
            waitingSince = null;
            everConnected = true;

            // Between the server reading the page and the subscription being up, an announcement is lost too. Ask
            // once after a quiet moment on the page, when no message has come in meanwhile: not at once (the page
            // was loaded a moment ago, and a request started now is aborted when the page is left right away), and
            // the timer goes with the page.
            const catchUp =
                first && !reloaded
                    ? setTimeout(() => {
                          if (!heard) {
                              router.reload({ only });
                          }
                      }, LIVE_CATCHUP_MS)
                    : null;
            const timer = setInterval(
                () => router.reload({ only }),
                LIVE_REFRESH_MS,
            );

            return () => {
                clearInterval(timer);
                if (catchUp !== null) {
                    clearTimeout(catchUp);
                }
            };
        }
    });

    return { status: () => status() as LiveStatus };
}

/**
 * Reloads `only` once for a burst of announcements: a scan that ends several
 * jobs at once is one reload, not one per message. The first message waits
 * 250 ms, so the others of the burst are in.
 */
export function reloadSoon(only: string[], wait = 250): void {
    const key = only.join(',');
    if (pending.has(key)) {
        return;
    }
    pending.set(
        key,
        setTimeout(() => {
            pending.delete(key);
            router.reload({ only });
        }, wait),
    );
}

const pending = new Map<string, ReturnType<typeof setTimeout>>();
