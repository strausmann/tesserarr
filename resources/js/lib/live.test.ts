// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync } from 'svelte';
import { SvelteMap } from 'svelte/reactivity';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The state the mocked Echo reports; a reactive map, so the effect of useLive reacts to it like to the real one.
const state = vi.hoisted(() => ({
    status: null as unknown as Map<string, string>,
}));
const echo = vi.hoisted(() => ({
    configured: false,
    configureEcho: vi.fn(),
    useEcho: vi.fn(),
}));
const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown> },
    poll: { start: vi.fn(), stop: vi.fn() },
    usePoll: vi.fn(),
    router: { reload: vi.fn() },
}));

vi.mock('@laravel/echo-svelte', () => ({
    configureEcho: (...args: unknown[]) => {
        echo.configured = true;
        echo.configureEcho(...args);
    },
    echoIsConfigured: () => echo.configured,
    useEcho: (...args: unknown[]) => echo.useEcho(...args),
    useConnectionStatus: () => () => state.status.get('v'),
}));
vi.mock('@inertiajs/svelte', () => ({
    page: inertia.page,
    router: inertia.router,
    usePoll: (...args: unknown[]) => {
        inertia.usePoll(...args);

        return inertia.poll;
    },
}));

const { effectRoot } = await import('./effect-root.svelte');
const {
    echoOptions,
    LIVE_POLL_ONLY,
    needsPolling,
    LIVE_CATCHUP_MS,
    LIVE_REFRESH_MS,
    POLL_INTERVAL_MS,
    reloadSoon,
    useLive,
} = await import('./live.svelte');

let cleanup: (() => void) | undefined;

function mountLive(onEvent: (payload: unknown) => void = () => {}) {
    let live!: ReturnType<typeof useLive>;
    cleanup = effectRoot(() => {
        live = useLive('status', '.connection.status.changed', onEvent);
    });
    flushSync();

    return live;
}

const setStatus = (value: string) => {
    state.status.set('v', value);
    flushSync();
};

beforeEach(() => {
    state.status = new SvelteMap([['v', 'connecting']]);
    echo.configured = false;
    inertia.page.props = { live: { key: 'public-key' } };
});

afterEach(() => {
    cleanup?.();
    cleanup = undefined;
    vi.clearAllMocks();
});

describe('needsPolling', () => {
    it.each(['reconnecting', 'disconnected', 'failed', 'unavailable'])(
        'polls while the connection is %s',
        (status) => {
            expect(needsPolling(status as never)).toBe(true);
        },
    );

    it.each(['connected', 'connecting'])(
        'does not poll while the connection is %s',
        (status) => {
            expect(needsPolling(status as never)).toBe(false);
        },
    );
});

describe('echoOptions', () => {
    it('opens the socket on the host the page was opened under, with the public key only', () => {
        const options = echoOptions(
            { key: 'public-key' },
            { hostname: 'tesserarr.example.org', port: '', protocol: 'https:' },
        );

        expect(options).toMatchObject({
            broadcaster: 'reverb',
            key: 'public-key',
            wsHost: 'tesserarr.example.org',
            wssPort: 443,
            forceTLS: true,
            enabledTransports: ['ws', 'wss'],
        });
        expect(JSON.stringify(options)).not.toMatch(/secret/i);
    });

    it('keeps the port of a plain http address', () => {
        const options = echoOptions(
            { key: 'k' },
            { hostname: 'localhost', port: '8080', protocol: 'http:' },
        );

        expect(options).toMatchObject({
            wsHost: 'localhost',
            wsPort: 8080,
            forceTLS: false,
        });
    });

    it('asks the session for the signature, with the token the browser holds at that moment', () => {
        document.cookie = 'XSRF-TOKEN=first%3D; path=/';
        const options = echoOptions(
            { key: 'k' },
            { hostname: 'h', port: '', protocol: 'https:' },
        ) as {
            channelAuthorization: {
                endpoint: string;
                headersProvider: () => Record<string, string>;
            };
        };

        expect(options.channelAuthorization.endpoint).toBe(
            '/broadcasting/auth',
        );
        expect(options.channelAuthorization.headersProvider()).toMatchObject({
            'X-XSRF-TOKEN': 'first=',
            'X-Requested-With': 'tesserarr',
        });
        document.cookie = 'XSRF-TOKEN=second; path=/';
        expect(
            options.channelAuthorization.headersProvider()['X-XSRF-TOKEN'],
        ).toBe('second');
        document.cookie =
            'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    });
});

describe('useLive', () => {
    it('listens on the private channel and hands the payload on', () => {
        const seen: unknown[] = [];
        mountLive((payload) => seen.push(payload));

        expect(echo.configureEcho).toHaveBeenCalledOnce();
        const [channel, event, callback] = echo.useEcho.mock.calls[0] as [
            string,
            string,
            (payload: unknown) => void,
        ];
        expect([channel, event]).toEqual([
            'status',
            '.connection.status.changed',
        ]);
        callback({ connection_id: 3, state: 'ok' });
        expect(seen).toEqual([{ connection_id: 3, state: 'ok' }]);
    });

    it('prepares the poll without starting it', () => {
        mountLive();

        expect(inertia.usePoll).toHaveBeenCalledWith(
            POLL_INTERVAL_MS,
            { only: LIVE_POLL_ONLY },
            { autoStart: false },
        );
        expect(POLL_INTERVAL_MS).toBe(30000);
        expect(LIVE_POLL_ONLY).toEqual(['satellites', 'connections']);
        expect(inertia.poll.start).not.toHaveBeenCalled();
    });

    it('starts polling on reconnecting, disconnected and failed', () => {
        mountLive();

        for (const status of ['reconnecting', 'disconnected', 'failed']) {
            inertia.poll.start.mockClear();
            inertia.poll.stop.mockClear();
            setStatus('connected');
            expect(inertia.poll.stop).toHaveBeenCalled();
            setStatus(status);
            expect(inertia.poll.start, status).toHaveBeenCalledOnce();
        }
    });

    it('stops polling when connected', () => {
        mountLive();
        setStatus('failed');
        inertia.poll.stop.mockClear();

        setStatus('connected');

        expect(inertia.poll.stop).toHaveBeenCalled();
        expect(inertia.poll.start).toHaveBeenCalledTimes(1);
    });

    it('asks once a minute while connected, and stops when the connection goes', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('connected');
            vi.advanceTimersByTime(LIVE_CATCHUP_MS);
            inertia.router.reload.mockClear();

            vi.advanceTimersByTime(LIVE_REFRESH_MS * 2);
            expect(inertia.router.reload).toHaveBeenCalledTimes(2);
            expect(inertia.router.reload).toHaveBeenCalledWith({
                only: LIVE_POLL_ONLY,
            });

            setStatus('failed');
            inertia.router.reload.mockClear();
            vi.advanceTimersByTime(LIVE_REFRESH_MS * 2);
            expect(inertia.router.reload).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('reloads once when the connection is back, for what was missed meanwhile', () => {
        mountLive();
        setStatus('connected');
        expect(inertia.router.reload).not.toHaveBeenCalled(); // the first connection: the page is current

        setStatus('disconnected');
        setStatus('connected');

        expect(inertia.router.reload).toHaveBeenCalledOnce();
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: LIVE_POLL_ONLY,
        });
    });

    it('reloads when the very first connection failed for a poll interval and a later one worked', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('failed');
            expect(inertia.router.reload).not.toHaveBeenCalled();

            vi.advanceTimersByTime(POLL_INTERVAL_MS);
            setStatus('connected');

            expect(inertia.router.reload).toHaveBeenCalledOnce();
            expect(inertia.router.reload).toHaveBeenCalledWith({
                only: LIVE_POLL_ONLY,
            });
        } finally {
            vi.useRealTimers();
        }
    });

    it('does not reload a page that has just opened when its socket was "unavailable" for a moment before it connected', () => {
        mountLive();
        setStatus('unavailable');
        setStatus('connected');

        // Nothing to catch up on: the page was loaded a moment ago, and a reload would be aborted when the page is left.
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('asks once, after a quiet moment, for what was announced between the page being read and the subscription', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('connected');
            vi.advanceTimersByTime(LIVE_CATCHUP_MS - 1);
            expect(inertia.router.reload).not.toHaveBeenCalled();

            vi.advanceTimersByTime(1);
            expect(inertia.router.reload).toHaveBeenCalledOnce();
            expect(inertia.router.reload).toHaveBeenCalledWith({
                only: LIVE_POLL_ONLY,
            });
        } finally {
            vi.useRealTimers();
        }
    });

    it('does not ask again when a message came in meanwhile, which refreshed the page anyway', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('connected');
            const callback = echo.useEcho.mock.calls[0][2] as (
                payload: unknown,
            ) => void;
            callback({ done: 1, total: 3 });

            vi.advanceTimersByTime(LIVE_CATCHUP_MS);

            expect(inertia.router.reload).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('asks nothing when the page is left before the quiet moment is over', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('connected');
            cleanup?.();
            cleanup = undefined;

            vi.advanceTimersByTime(LIVE_CATCHUP_MS * 2);

            expect(inertia.router.reload).not.toHaveBeenCalled();
        } finally {
            vi.useRealTimers();
        }
    });

    it('asks for what was missed only once on the first connection, not again on a later one that already reloaded', () => {
        vi.useFakeTimers();
        try {
            mountLive();
            setStatus('connected');
            setStatus('disconnected');
            setStatus('connected');
            expect(inertia.router.reload).toHaveBeenCalledOnce();

            vi.advanceTimersByTime(LIVE_CATCHUP_MS * 2);
            expect(inertia.router.reload).toHaveBeenCalledOnce();
        } finally {
            vi.useRealTimers();
        }
    });

    it('polls from the start when the server offers no live connection', () => {
        inertia.page.props = { live: null };
        const live = mountLive();

        expect(echo.configureEcho).not.toHaveBeenCalled();
        expect(echo.useEcho).not.toHaveBeenCalled();
        expect(inertia.poll.start).toHaveBeenCalledOnce();
        expect(live.status()).toBe('unavailable');
    });

    it('configures Echo once however many components ask', () => {
        mountLive();
        cleanup?.();
        mountLive();

        expect(echo.configureEcho).toHaveBeenCalledOnce();
    });

    it('reports the state of the connection to the page', () => {
        const live = mountLive();
        setStatus('reconnecting');

        expect(live.status()).toBe('reconnecting');
    });
});

describe('reloadSoon', () => {
    it('reloads once for a burst of announcements', () => {
        vi.useFakeTimers();
        try {
            reloadSoon(['satellites']);
            reloadSoon(['satellites']);
            reloadSoon(['satellites']);
            expect(inertia.router.reload).not.toHaveBeenCalled();

            vi.advanceTimersByTime(250);
            expect(inertia.router.reload).toHaveBeenCalledOnce();
            expect(inertia.router.reload).toHaveBeenCalledWith({
                only: ['satellites'],
            });

            // The next burst reloads again.
            reloadSoon(['satellites']);
            vi.advanceTimersByTime(250);
            expect(inertia.router.reload).toHaveBeenCalledTimes(2);
        } finally {
            vi.useRealTimers();
        }
    });

    it('keeps the bursts of different props apart', () => {
        vi.useFakeTimers();
        try {
            reloadSoon(['satellites']);
            reloadSoon(['connections']);
            vi.advanceTimersByTime(250);

            expect(inertia.router.reload).toHaveBeenCalledTimes(2);
        } finally {
            vi.useRealTimers();
        }
    });
});
