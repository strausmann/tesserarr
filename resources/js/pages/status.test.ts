// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/status' },
    router: {
        reload: vi.fn((o?: { onFinish?: () => void }) => o?.onFinish?.()),
        get: vi.fn(),
        visit: vi.fn(),
        on: vi.fn(() => () => {}),
    },
}));
const live = vi.hoisted(() => ({
    useLive: vi.fn((..._args: unknown[]) => ({
        status: (): string => 'connected',
    })),
    reloadSoon: vi.fn(),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/live.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    useLive: live.useLive,
    reloadSoon: live.reloadSoon,
}));

const api = vi.hoisted(() => ({ testAll: vi.fn() }));
vi.mock('@/lib/status', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    testAll: api.testAll,
}));

const { default: Status } = await import('./Status.svelte');

let app: ReturnType<typeof mount> | undefined;

const row = {
    slug: 'sonarr-1',
    name: 'Sonarr',
    kind: 'sonarr',
    state: 'ok',
    version: '4.0.1',
    latency_ms: 12,
    error_class: null,
    reauth_required: false,
    checked_at: null,
    via_satellite: null,
};
const noBackups = {
    files: [],
    keep: 5,
    total_bytes: 0,
    free_bytes: null,
    writable: true,
    warning: null,
};

async function render(
    status: string = 'connected',
    over: Record<string, unknown> = {},
) {
    inertia.page.props = { translations: {}, errors: {} };
    live.useLive.mockReturnValueOnce({ status: () => status });
    app = mount(Status as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            ...over,
            connections: over.connections ?? [
                {
                    slug: 'sonarr-1',
                    name: 'Sonarr',
                    kind: 'sonarr',
                    state: 'ok',
                    version: '4.0.1',
                    latency_ms: 12,
                    error_class: null,
                    reauth_required: false,
                    checked_at: null,
                    via_satellite: null,
                },
            ],
            satellites: over.satellites ?? [],
            backups: over.backups ?? noBackups,
        },
    });
    flushSync();
    await tick();
}

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

describe('the status page, live', () => {
    it('listens for connections, satellites and the progress of "Test all", and reloads what it shows', async () => {
        await render();

        const [channel, event, onEvent, only] = live.useLive.mock.calls[0] as [
            string,
            string[],
            () => void,
            string[],
        ];
        expect(channel).toBe('status');
        expect(event).toEqual([
            '.connection.status.changed',
            '.satellite.status.changed',
            '.connection.test.progress',
        ]);
        expect(only).toEqual([
            'satellites',
            'connections',
            'test_run',
            'test_result',
        ]);
        onEvent();
        expect(live.reloadSoon).toHaveBeenCalledWith(only);
    });

    it.each([
        ['connected', 'live'],
        ['connecting', 'connecting'],
        ['reconnecting', 'polling'],
        ['disconnected', 'polling'],
        ['failed', 'polling'],
        ['unavailable', 'polling'],
    ])('names the way it stays current: %s is %s', async (status, mode) => {
        await render(status);

        const indicator = document.querySelector('[data-live]');
        expect(indicator?.getAttribute('data-live')).toBe(mode);
        expect(indicator?.textContent).toContain(`live.${mode}`);
    });

    it('says in a sentence that the live connection is lost and when it last asked, only while it polls', async () => {
        await render('disconnected');
        expect(
            document.querySelector('[data-live-lost]')?.textContent,
        ).toContain('live.last_ask');

        document.body.innerHTML = '';
        await render('connected');
        expect(document.querySelector('[data-live-lost]')).toBeNull();
    });

    it('keeps the rows it was given', async () => {
        await render();

        expect(document.body.textContent).toContain('Sonarr');
    });

    it('says so when there is no connection yet, and offers no test of nothing', async () => {
        await render('connected', { connections: [], can_test: true });
        expect(document.body.textContent).not.toContain('status.test_all');

        expect(
            document.querySelector('table[aria-label="status.services"]'),
        ).toBeNull();
        expect(document.body.textContent).toContain('status.services_empty');
    });

    it('names the failure of a connection that did not answer, and nothing for one that did', async () => {
        await render('connected', {
            connections: [
                { ...row, state: 'down', error_class: 'unreachable' },
                { ...row, slug: 'radarr-1', name: 'Radarr', kind: 'radarr' },
            ],
        });

        const rows = document.querySelectorAll('tbody tr');
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain('connections.error.');
        expect(rows[1].textContent).not.toContain('connections.error.');
    });

    it('adds the open column only for an account that may see connections, with a link or the hint', async () => {
        await render('connected', {
            can_open: true,
            connections: [
                { ...row, open_url: 'https://sonarr.example.org/' },
                {
                    ...row,
                    slug: 'radarr-1',
                    name: 'Radarr',
                    kind: 'radarr',
                    open_url: null,
                },
            ],
        });

        expect(document.querySelectorAll('thead th')).toHaveLength(6);
        const rows = document.querySelectorAll('tbody tr');
        expect(rows[0].querySelector('a.tr-open')?.getAttribute('href')).toBe(
            'https://sonarr.example.org/',
        );
        expect(rows[1].querySelector('a')?.getAttribute('target')).toBeNull();
        expect(rows[1].textContent).toContain('status.open.none');
    });

    it('draws no open column without the right', async () => {
        await render('connected', {
            connections: [{ ...row, open_url: 'https://leak.example.org/' }],
        });

        expect(document.querySelectorAll('thead th')).toHaveLength(5);
        expect(document.querySelector('a.tr-open')).toBeNull();
    });

    it('offers "Open" in the card list from 720 px up, beside the row link and not inside it', async () => {
        const connections = [
            { ...row, open_url: 'https://sonarr.example.org/' },
            { ...row, slug: 'radarr-1', name: 'Radarr', open_url: null },
        ];
        await render('connected', { can_open: true, connections });

        const cards = document.querySelectorAll(
            'ul[aria-label="status.services"] li',
        );
        const open = cards[0].querySelector('a.tr-open')!;
        expect(open.getAttribute('href')).toBe('https://sonarr.example.org/');
        expect(open.closest('.tr-cardrow-body')).toBeNull();
        // Under 720 px the row leads to the connection page only (Status-Phone.dc.html).
        expect(open.closest('.tr-only-wide')).not.toBeNull();
        expect(cards[1].querySelector('a.tr-open')).toBeNull();
        expect(cards[1].querySelector('.tr-cardrow-aside')).toBeNull();

        document.body.innerHTML = '';
        await render('connected', { connections });
        expect(document.querySelector('a.tr-open')).toBeNull();
    });

    it('lists the backups with their total, and shows a warning', async () => {
        await render('connected', {
            backups: {
                files: [
                    {
                        name: 'a.sql',
                        created_at: '2026-12-01T10:00:00Z',
                        app_version: '0.1.0',
                        bytes: 2048,
                    },
                ],
                keep: 5,
                total_bytes: 2048,
                free_bytes: 1048576,
                writable: false,
                warning: 'not_writable',
            },
        });

        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'status.backups_warn.not_writable',
        );
        expect(document.body.textContent).toContain('0.1.0');
        expect(document.body.textContent).toContain('status.backups_total');
        expect(document.body.textContent).toContain('status.backups_free');
    });

    it('lists the satellites with state, last report, version and shares, and links them only with the right', async () => {
        const satellite = {
            id: 1,
            name: 'Keller',
            state: 'online',
            version: '0.1.0',
            last_seen_at: new Date().toISOString(),
            shares: ['Serien'],
        };
        await render('connected', {
            satellites: [satellite],
            can_see_shares: true,
        });

        const table = document.querySelector(
            'table[aria-label="status.satellites"]',
        );
        expect(table?.textContent).toContain('Keller');
        expect(table?.textContent).toContain('satellites.state.online');
        expect(table?.textContent).toContain('Serien');
        expect(table?.querySelector('a')).toBeNull();
        expect(
            document.querySelectorAll('ul[aria-label="status.satellites"] a'),
        ).toHaveLength(0);

        document.body.innerHTML = '';
        await render('connected', {
            satellites: [satellite],
            can_open_satellites: true,
        });
        expect(
            document
                .querySelector('table[aria-label="status.satellites"] a')
                ?.getAttribute('href'),
        ).toMatch(/\/satellites$/);
    });

    it('says so when there is no satellite', async () => {
        await render();

        expect(document.body.textContent).toContain('status.satellites_empty');
    });

    it('draws "Test all" only for an account that may test, and never twice at once', async () => {
        await render();
        expect(document.body.textContent).not.toContain('status.test_all');

        document.body.innerHTML = '';
        await render('connected', { can_test: true });
        const buttons = [...document.querySelectorAll('button')].filter((b) =>
            b.textContent?.includes('status.test_all'),
        );
        expect(buttons).toHaveLength(2);

        api.testAll.mockResolvedValue('started');
        buttons[0].click();
        buttons[0].click();
        await tick();
        expect(api.testAll).toHaveBeenCalledTimes(1);
        await tick();
        expect(inertia.router.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['satellites', 'connections', 'test_run', 'test_result'],
            }),
        );
    });

    it('says the rate limit with its wait as a note, not as a failure of the test', async () => {
        api.testAll.mockImplementation(
            async (
                _send: unknown,
                onWait: (seconds: number | null) => void,
            ) => {
                onWait(40);

                return 'throttled';
            },
        );
        await render('connected', { can_test: true });

        (
            document.querySelector('button.tr-button') as HTMLButtonElement
        ).click();
        await tick();
        await tick();

        const note = document.querySelector('[data-test-all-throttled]');
        expect(note?.textContent).toContain('request.throttled_seconds');
        expect(note?.getAttribute('role')).toBe('status');
        expect(document.body.textContent).not.toContain(
            'status.test_all.failed',
        );
    });

    it('tells at once that the click was heard, and keeps the button shut until the run is on the page', async () => {
        let answer: (r: string) => void = () => {};
        api.testAll.mockReturnValue(new Promise((r) => (answer = r)));
        let finish: () => void = () => {};
        inertia.router.reload.mockImplementationOnce(
            (o?: { onFinish?: () => void }) => {
                finish = () => o?.onFinish?.();
            },
        );
        await render('connected', { can_test: true });
        const button = document.querySelector(
            'button.tr-button',
        ) as HTMLButtonElement;

        button.click();
        await tick();
        expect(document.body.textContent).toContain('status.test_all.starting');
        expect(button.disabled).toBe(true);

        answer('started');
        await tick();
        await tick();
        expect(button.disabled).toBe(true);

        finish();
        await tick();
        expect(document.body.textContent).not.toContain(
            'status.test_all.starting',
        );
    });

    it('says that a queued run waits, and that one stopped or never started did', async () => {
        await render('connected', {
            can_test: true,
            test_run: { state: 'waiting', total: 3, done: 0, current: null },
        });
        expect(
            document.querySelector('[data-test-all-progress]')?.textContent,
        ).toContain('status.test_all.waiting');

        for (const [outcome, key] of [
            ['cancelled', 'status.test_all.cancelled'],
            ['not_started', 'status.test_all.not_started'],
            ['done', 'status.test_all.finished'],
        ]) {
            document.body.innerHTML = '';
            await render('connected', {
                can_test: true,
                test_result: { outcome, total: 3, done: 1 },
            });
            expect(
                document.querySelector('[data-test-all-result]')?.textContent,
            ).toContain(key);
            expect(
                document
                    .querySelector('[data-test-all-result]')
                    ?.getAttribute('role'),
            ).toBe(outcome === 'done' ? 'status' : 'alert');
        }
    });

    it('draws the media shares only when the page was given the right to see them', async () => {
        const satellite = {
            id: 1,
            name: 'Keller',
            state: 'online',
            version: '0.1.0',
            last_seen_at: null,
            shares: ['GEHEIME-FREIGABE'],
        };
        await render('connected', { satellites: [satellite] });
        expect(document.body.textContent).not.toContain('GEHEIME-FREIGABE');
        expect(document.body.textContent).not.toContain('status.col.shares');

        document.body.innerHTML = '';
        await render('connected', {
            satellites: [satellite],
            can_see_shares: true,
        });
        expect(document.body.textContent).toContain('GEHEIME-FREIGABE');
    });

    it('gives a phone row of a failed service its error and when it was checked', async () => {
        await render('connected', {
            connections: [
                {
                    ...row,
                    state: 'down',
                    error_class: 'unreachable',
                    checked_at: new Date().toISOString(),
                },
            ],
        });

        const card = document.querySelector(
            'ul[aria-label="status.services"] li',
        );
        expect(
            card?.querySelector('.tr-cardrow-detail')?.textContent,
        ).toContain('connections.error.');
        expect(card?.textContent).toContain('status.checked_ago');
    });

    it.each([
        ['running', 'status.test_all.running'],
        ['nothing', 'status.test_all.none'],
        ['denied', 'status.test_all.denied'],
        ['failed', 'status.test_all.failed'],
    ])('names why "Test all" did not start: %s', async (result, text) => {
        api.testAll.mockResolvedValue(result);
        await render('connected', { can_test: true });

        (
            document.querySelector('button.tr-button') as HTMLButtonElement
        ).click();
        await tick();
        await tick();

        expect(document.body.textContent).toContain(text);
    });

    it('shows the progress of a run, disables the button and marks the row that is being tested', async () => {
        await render('connected', {
            can_test: true,
            test_run: {
                state: 'running',
                total: 3,
                done: 1,
                current: 'sonarr-1',
            },
        });

        expect(document.body.textContent).toContain('status.test_all.busy');
        for (const b of document.querySelectorAll('button.tr-button')) {
            expect((b as HTMLButtonElement).disabled).toBe(true);
        }
        expect(document.querySelector('[data-testing]')?.textContent).toContain(
            'status.row.testing',
        );
    });

    it('marks the rows whose test has not begun as pending, in the table and on the phone', async () => {
        await render('connected', {
            can_test: true,
            connections: [
                { ...row, slug: 'a', name: 'Alpha' },
                { ...row, slug: 'b', name: 'Beta' },
                { ...row, slug: 'c', name: 'Gamma' },
            ],
            test_run: {
                state: 'running',
                total: 3,
                done: 0,
                current: 'a',
                pending: ['b', 'c'],
            },
        });

        expect(document.querySelectorAll('[data-testing]')).toHaveLength(2);
        expect(document.querySelectorAll('[data-pending]')).toHaveLength(4);
        const betaRow = [...document.querySelectorAll('tbody tr')].find((r) =>
            r.textContent?.includes('Beta'),
        );
        expect(betaRow?.querySelector('[data-pending]')?.textContent).toContain(
            'status.row.pending',
        );
        const alphaRow = [...document.querySelectorAll('tbody tr')].find((r) =>
            r.textContent?.includes('Alpha'),
        );
        expect(alphaRow?.querySelector('[data-pending]')).toBeNull();
    });

    it('shows no error text of the last test on the phone under a row that is pending or being tested, and keeps it for the others', async () => {
        const failed = {
            ...row,
            state: 'down',
            error_class: 'unreachable',
            checked_at: new Date().toISOString(),
        };
        await render('connected', {
            can_test: true,
            connections: [
                { ...failed, slug: 'a', name: 'Alpha' },
                { ...failed, slug: 'b', name: 'Beta' },
                { ...failed, slug: 'c', name: 'Gamma' },
            ],
            test_run: {
                state: 'running',
                total: 3,
                done: 1,
                current: 'b',
                pending: ['c'],
            },
        });

        const cards = [
            ...document.querySelectorAll('ul[aria-label="status.services"] li'),
        ];
        const detail = (name: string) =>
            cards
                .find((c) => c.textContent?.includes(name))
                ?.querySelector('.tr-cardrow-detail')?.textContent ?? '';
        expect(detail('Alpha')).toContain('connections.error.');
        expect(detail('Beta')).toBe('');
        expect(detail('Gamma')).toBe('');
    });

    it('links a service to its page only for an account that may see connections', async () => {
        await render();
        expect(
            document.querySelector('a[href*="/admin/connections/"]'),
        ).toBeNull();

        document.body.innerHTML = '';
        await render('connected', { can_open: true });
        expect(
            document.querySelectorAll('a[href*="/admin/connections/sonarr-1"]')
                .length,
        ).toBeGreaterThanOrEqual(2);
    });
});

// The magnifier of the top bar (Status-Phone.dc.html): the services and satellites on the page, by name, kind or line.
describe('the search of the top bar', () => {
    const satellite = {
        id: 7,
        name: 'Keller',
        state: 'online',
        version: '0.1.0',
        last_seen_at: null,
    };
    const second = {
        ...row,
        slug: 'syncthing-1',
        name: 'Syncthing Keller',
        kind: 'syncthing',
        via_satellite: 'Keller',
    };

    async function source(over: Record<string, unknown> = {}) {
        await render('connected', {
            connections: [row, second],
            satellites: [satellite],
            ...over,
        });
        const { searchBar } = await import('@/lib/search-bar.svelte');

        return searchBar.source!;
    }
    const signal = () => new AbortController().signal;
    /** The status page answers with a plain list: its rows are all there. */
    const hits = async (
        found: Awaited<ReturnType<typeof source>>,
        query: string,
    ) => {
        const answer = await found.lookup(query, signal());

        return Array.isArray(answer) ? answer : answer.results;
    };

    it('finds services and satellites by name or kind and labels each with its kind', async () => {
        const found = await source();

        expect(found.minLength ?? 1).toBe(1);
        expect((await hits(found, 'son')).map((r) => [r.key, r.tag])).toEqual([
            ['connection:sonarr-1', 'connections.kind.sonarr'],
        ]);
        expect((await hits(found, 'keller')).map((r) => r.key)).toEqual([
            'connection:syncthing-1',
            'satellite:7',
        ]);
        expect(await found.lookup('radarr', signal())).toEqual([]);
    });

    it('finds only what the page was sent: no row, no hit', async () => {
        const found = await source({ connections: [], satellites: [] });

        expect(await found.lookup('son', signal())).toEqual([]);
        expect(await found.lookup('keller', signal())).toEqual([]);
    });

    it('marks a hit as information when the account may not open it', async () => {
        const closed = await source();
        expect(
            (await hits(closed, 'keller')).map((r) => [r.key, r.inert]),
        ).toEqual([
            ['connection:syncthing-1', true],
            ['satellite:7', true],
        ]);

        document.body.innerHTML = '';
        const opening = await source({
            can_open: true,
            can_open_satellites: true,
        });
        expect((await hits(opening, 'keller')).map((r) => r.inert)).toEqual([
            false,
            false,
        ]);
    });

    it('opens the connection or the satellites with the right to, and does nothing without it', async () => {
        const opening = await source({
            can_open: true,
            can_open_satellites: true,
        });
        opening.onpick({ key: 'connection:sonarr-1', name: 'Sonarr', sub: '' });
        opening.onpick({ key: 'satellite:7', name: 'Keller', sub: '' });
        expect(inertia.router.visit).toHaveBeenNthCalledWith(
            1,
            '/admin/connections/sonarr-1',
        );
        expect(inertia.router.visit).toHaveBeenNthCalledWith(2, '/satellites');

        vi.clearAllMocks();
        document.body.innerHTML = '';
        const closed = await source();
        closed.onpick({ key: 'connection:sonarr-1', name: 'Sonarr', sub: '' });
        closed.onpick({ key: 'satellite:7', name: 'Keller', sub: '' });
        expect(inertia.router.visit).not.toHaveBeenCalled();
    });
});
