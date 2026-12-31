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
    authorizeChannel,
    LIVE_REFRESH_MS,
    POLL_INTERVAL_MS,
    reloadSoon,
    stampListeners,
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

describe('authorizeChannel', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        stampListeners.clear();
    });

    it('asks the session for the signature of the channel and hands the stamp of the answer to the pages', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            headers: new Headers(),
            json: () => Promise.resolve({ auth: 'key:signature', stamp: 7 }),
        });
        vi.stubGlobal('fetch', fetchMock);
        const stamps: number[] = [];
        stampListeners.add((stamp) => stamps.push(stamp));

        const answer = await new Promise((resolve) =>
            authorizeChannel(
                { socketId: '1.2', channelName: 'private-status' },
                (error, data) => resolve({ error, data }),
            ),
        );
        await Promise.resolve();

        expect(answer).toEqual({
            error: null,
            data: { auth: 'key:signature', stamp: 7 },
        });
        expect(stamps).toEqual([7]);
        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/broadcasting/auth');
        expect(init.method).toBe('POST');
        expect(init.body).toBe('socket_id=1.2&channel_name=private-status');
        expect(init.headers).toMatchObject({
            'X-Requested-With': 'tesserarr',
        });
    });

    it('reports a refusal as an error and tells the pages nothing', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: false,
                status: 403,
                headers: new Headers(),
            }),
        );
        const stamps: number[] = [];
        stampListeners.add((stamp) => stamps.push(stamp));

        const answer = (await new Promise((resolve) =>
            authorizeChannel(
                { socketId: '1.2', channelName: 'private-status' },
                (error, data) => resolve({ error, data }),
            ),
        )) as { error: Error | null; data: unknown };

        expect(answer.error?.message).toContain('403');
        expect(answer.data).toBeNull();
        expect(stamps).toEqual([]);
    });

    it.each([
        [401, false],
        [403, false],
        [419, false],
        [429, true],
        [500, true],
    ])(
        'after %i keeps the history key of the tab: %s',
        async (status, kept) => {
            sessionStorage.setItem('historyKey', 'key');
            vi.stubGlobal(
                'fetch',
                vi.fn().mockResolvedValue({
                    ok: false,
                    status,
                    headers: new Headers(),
                }),
            );

            await new Promise((resolve) =>
                authorizeChannel(
                    { socketId: '1.2', channelName: 'private-status' },
                    () => resolve(null),
                ),
            );

            expect(sessionStorage.getItem('historyKey') !== null).toBe(kept);
        },
    );

    it('tells the pages nothing when the answer has no stamp', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                headers: new Headers(),
                json: () => Promise.resolve({ auth: 'key:signature' }),
            }),
        );
        const stamps: number[] = [];
        stampListeners.add((stamp) => stamps.push(stamp));

        await new Promise((resolve) =>
            authorizeChannel(
                { socketId: '1.2', channelName: 'private-status' },
                () => resolve(null),
            ),
        );
        await Promise.resolve();

        expect(stamps).toEqual([]);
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

    it('asks once for what was announced between the page being read and the subscription, when the stamp of the authorisation is not the one the page was read with', () => {
        inertia.page.props = { live: { key: 'public-key', stamp: 4 } };
        mountLive();

        for (const listener of stampListeners) {
            listener(5);
        }

        expect(inertia.router.reload).toHaveBeenCalledOnce();
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: [...LIVE_POLL_ONLY, 'live'],
        });
    });

    it('asks nothing when the stamp is the one the page was read with', () => {
        inertia.page.props = { live: { key: 'public-key', stamp: 4 } };
        mountLive();

        for (const listener of stampListeners) {
            listener(4);
        }

        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('asks once for one stamp, however many channels answer with it', () => {
        inertia.page.props = { live: { key: 'public-key', stamp: 4 } };
        mountLive();

        for (const listener of stampListeners) {
            listener(5);
            listener(5);
        }

        expect(inertia.router.reload).toHaveBeenCalledOnce();
    });

    it('asks nothing for a stamp once the page is left', () => {
        inertia.page.props = { live: { key: 'public-key', stamp: 4 } };
        mountLive();
        cleanup?.();
        cleanup = undefined;

        for (const listener of stampListeners) {
            listener(5);
        }

        expect(stampListeners.size).toBe(0);
        expect(inertia.router.reload).not.toHaveBeenCalled();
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
