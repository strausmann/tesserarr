// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/status' },
    router: { reload: vi.fn(), get: vi.fn() },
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
    it('listens for the state of a connection and reloads only the connections', async () => {
        await render();

        const [channel, event, onEvent] = live.useLive.mock.calls[0] as [
            string,
            string,
            () => void,
        ];
        expect([channel, event]).toEqual([
            'status',
            '.connection.status.changed',
        ]);
        onEvent();
        expect(live.reloadSoon).toHaveBeenCalledWith(['connections']);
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

    it('keeps the rows it was given', async () => {
        await render();

        expect(document.body.textContent).toContain('Sonarr');
    });

    it('says so when there is no connection yet', async () => {
        await render('connected', { connections: [] });

        expect(
            document.querySelector('table[aria-label="status.connections"]'),
        ).toBeNull();
        expect(document.body.textContent).toContain('status.connections_empty');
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

        expect(document.querySelectorAll('thead th')).toHaveLength(4);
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

        expect(document.querySelectorAll('thead th')).toHaveLength(3);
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
});
