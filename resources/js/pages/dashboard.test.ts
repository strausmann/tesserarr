// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/dashboard' },
    router: {
        reload: vi.fn(),
        get: vi.fn(),
        put: vi.fn(),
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

const { default: Dashboard } = await import('./Dashboard.svelte');

let app: ReturnType<typeof mount> | undefined;

const connection = (over: Record<string, unknown> = {}) => ({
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
    ...over,
});
const satellite = (over: Record<string, unknown> = {}) => ({
    id: 1,
    name: 'Keller',
    state: 'online',
    version: '0.1.0',
    last_seen_at: new Date().toISOString(),
    ...over,
});
const invitation = (id: number, over: Record<string, unknown> = {}) => ({
    id,
    kind: 'access',
    note: `For guest ${id}`,
    expires_at: new Date(Date.now() + 3 * 86_400_000).toISOString(),
    created_at: null,
    created_by: 'alice',
    via: 'ui',
    for_user: null,
    ...over,
});
const line = (id: number) => ({
    id,
    at: '2026-12-01T10:00:00Z',
    who: 'alice',
    source: 'ui',
    action: 'invitation.create',
    subject: null,
    outcome: 'done',
});

async function render(props: Record<string, unknown>) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(Dashboard as Component<Record<string, unknown>>, {
        target: document.body,
        props,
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

const headings = () =>
    [...document.querySelectorAll('h2')].map((h) => h.textContent?.trim());

describe('the start page', () => {
    it('draws only the sections that were delivered, and says so when none was', async () => {
        await render({});

        expect(headings()).toEqual(['dashboard.nothing.title']);
        expect(live.useLive).not.toHaveBeenCalled();
    });

    it('shows the health with real rows and listens on the status channel', async () => {
        await render({
            health: {
                satellites: [satellite()],
                connections: [
                    connection({
                        state: 'unreachable',
                        error_class: 'timeout',
                    }),
                ],
            },
        });

        expect(headings()).toEqual(['dashboard.health.title']);
        expect(document.body.textContent).toContain('Keller');
        expect(document.body.textContent).toContain('Sonarr');
        expect(document.body.textContent).toContain(
            'connections.error.timeout',
        );
        const [channel, , , only] = live.useLive.mock.calls[0] as [
            string,
            string[],
            () => void,
            string[],
        ];
        expect([channel, only]).toEqual(['status', ['health']]);
    });

    it('counts the tiles of the phone, a satellite that has not reported apart, and names the failure', async () => {
        await render({
            health: {
                satellites: [
                    satellite(),
                    satellite({ id: 2, state: 'stale' }),
                    satellite({ id: 3, state: 'offline' }),
                    satellite({ id: 4, state: 'waiting' }),
                ],
                connections: [
                    connection(),
                    connection({
                        slug: 'radarr-1',
                        name: 'Radarr',
                        state: 'unreachable',
                        error_class: 'timeout',
                    }),
                ],
            },
        });

        const tiles = [...document.querySelectorAll('.tr-tile-count')].map(
            (n) => n.textContent,
        );
        expect(tiles).toEqual(['1', '1', '1', '1', '1', '0']);
        expect(
            document.querySelector('.tr-only-narrow .tr-error')?.textContent,
        ).toContain('Radarr');
        expect(
            document.querySelector('.tr-only-narrow')?.textContent,
        ).toContain('dashboard.health.waiting');
    });

    it('puts the satellites that have not reported directly under the satellite tiles, before the connections', async () => {
        await render({
            health: {
                satellites: [satellite({ state: 'waiting' })],
                connections: [connection()],
            },
        });

        const text = (document.querySelector('.tr-only-narrow') as HTMLElement)
            .textContent as string;
        const waiting = text.indexOf('dashboard.health.waiting');
        expect(waiting).toBeGreaterThan(
            text.indexOf('satellites.state.offline'),
        );
        expect(waiting).toBeLessThan(
            text.indexOf('dashboard.health.connections_count'),
        );
    });

    it('names the failed connections on the phone, three at most, and counts the rest with a link', async () => {
        const failing = [1, 2, 3, 4, 5].map((n) =>
            connection({
                slug: `c-${n}`,
                name: `Failing ${n}`,
                state: 'unreachable',
                error_class: 'timeout',
            }),
        );
        await render({ health: { satellites: [], connections: failing } });

        const errors = [
            ...document.querySelectorAll('.tr-only-narrow p.tr-error'),
        ].map((p) => p.textContent?.trim() ?? '');
        expect(errors).toHaveLength(4);
        expect(errors.slice(0, 3).join(' ')).toContain('Failing 1');
        expect(errors.slice(0, 3).join(' ')).toContain('Failing 3');
        expect(errors.join(' ')).not.toContain('Failing 4');
        expect(errors[3]).toContain('dashboard.health.more_failures');
        expect(
            document
                .querySelector('.tr-only-narrow p.tr-error a')
                ?.getAttribute('href'),
        ).toMatch(/\/status$/);
    });

    it('marks a log line that was refused or failed, as the log page does, in the table and in the list', async () => {
        await render({
            audit: [line(1), { ...line(2), outcome: 'denied' }],
        });

        const tags = [...document.querySelectorAll('.tr-tag--bad')];
        expect(tags).toHaveLength(2);
        expect(
            tags.every((t) => t.textContent === 'audit.outcome.denied'),
        ).toBe(true);
        expect(
            document.querySelector('tbody tr:first-child .tr-tag--bad'),
        ).toBeNull();
    });

    it('keeps the heading for screen readers on the phone, where the bar names the page already', async () => {
        await render({ audit: [] });

        const h1 = document.querySelector('h1');
        expect(document.querySelectorAll('h1')).toHaveLength(1);
        // The one rule for every page (`.tr-page-title` is for the screen reader only below 1024 px, where the bar of
        // the frame names the page); the e2e gate measures that it is hidden.
        expect(h1?.className).toBe('tr-page-title');
        // The header that holds only that heading takes no room on a phone.
        expect(h1?.parentElement?.className).toContain('tr-page-header--bare');
    });

    it('names role and origin in an invitation row', async () => {
        await render({
            invitations: { total: 1, items: [invitation(1)], can_open: false },
        });

        expect(document.querySelector('.tr-cardrow')?.textContent).toContain(
            'invitations.via.ui',
        );
    });

    it('says in a sentence that the live connection is lost, while the page polls', async () => {
        live.useLive.mockReturnValueOnce({ status: () => 'disconnected' });
        await render({ health: { satellites: [], connections: [] } });

        expect(
            document.querySelector('[data-live-lost]')?.textContent,
        ).toContain('live.last_ask');
    });

    it('says what is missing when the instance has nothing to watch yet', async () => {
        await render({ health: { satellites: [], connections: [] } });

        expect(document.body.textContent).toContain(
            'dashboard.health.empty.title',
        );
    });

    it('lists five invitations at most with the rest counted, and links only with the right', async () => {
        await render({
            invitations: {
                total: 7,
                items: [1, 2, 3, 4, 5].map((n) => invitation(n)),
                can_open: false,
            },
        });

        expect(document.querySelectorAll('.tr-cardrow')).toHaveLength(5);
        expect(document.querySelector('.tr-cardrow a')).toBeNull();
        expect(document.body.textContent).toContain(
            'dashboard.invitations.more',
        );
        expect(live.useLive).not.toHaveBeenCalled();
    });

    it('links the invitations to the users page for somebody who may open them', async () => {
        await render({
            invitations: { total: 1, items: [invitation(1)], can_open: true },
        });

        expect(
            document.querySelector('.tr-cardrow a')?.getAttribute('href'),
        ).toMatch(/\/users$/);
    });

    it('says that there is no open invitation, not that it may not show them', async () => {
        await render({ invitations: { total: 0, items: [], can_open: true } });

        expect(document.body.textContent).toContain(
            'dashboard.invitations.empty.title',
        );
    });

    it('shows the log lines through the same wording as the log page, with the link to all of it', async () => {
        await render({ audit: [line(1), line(2)] });

        expect(document.querySelectorAll('tbody tr')).toHaveLength(2);
        expect(document.body.textContent).toContain(
            'audit.action.invitation.create',
        );
        expect(
            [...document.querySelectorAll('a')].some((a) =>
                a.getAttribute('href')?.endsWith('/audit'),
            ),
        ).toBe(true);
    });

    it('says that the log is empty', async () => {
        await render({ audit: [] });

        expect(document.body.textContent).toContain(
            'dashboard.audit.empty.title',
        );
    });
});
