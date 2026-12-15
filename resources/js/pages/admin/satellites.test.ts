// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/satellites' },
    router: { reload: vi.fn(), get: vi.fn() },
}));

const live = vi.hoisted(() => ({
    useLive: vi.fn((..._args: unknown[]) => ({
        status: (): string => 'connected',
    })),
    reloadSoon: vi.fn(),
}));
vi.mock('@/lib/live.svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    useLive: live.useLive,
    reloadSoon: live.reloadSoon,
}));
vi.mock('@/lib/confirmation.svelte', () => ({
    ensureConfirmed: vi.fn(async () => true),
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Satellites } = await import('./Satellites.svelte');

let app: ReturnType<typeof mount> | undefined;

const row = (over: Record<string, unknown> = {}) => ({
    id: 1,
    name: 'Keller',
    state: 'online',
    version: '0.1.0',
    protocol: 1,
    capabilities: ['probe'],
    roots: ['tv'],
    active_job_ids: [],
    finished_job_ids: [],
    registered_at: '2026-11-12T10:00:00Z',
    last_seen_at: new Date().toISOString(),
    token_last_used_at: new Date().toISOString(),
    last_job: {
        id: 5,
        type: 'probe',
        status: 'done',
        at: new Date().toISOString(),
    },
    shares: ['Filme', 'Serien'],
    ...over,
});

async function render(props: Record<string, unknown>) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(Satellites as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            central_url: 'https://tesserarr.example.org',
            version: '0.1.0',
            ...props,
        },
    });
    flushSync();
    await tick();
}

const settle = async () => {
    for (let i = 0; i < 6; i++) {
        await tick();
        await Promise.resolve();
    }
    flushSync();
};

const click = async (el: Element | null) => {
    (el as HTMLElement).click();
    await settle();
};
const button = (label: string) =>
    [...document.querySelectorAll('button')].find(
        (b) =>
            b.textContent?.includes(label) ||
            b.getAttribute('aria-label')?.includes(label),
    ) ?? null;

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    inertia.router.reload.mockReset();
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.useRealTimers();
});

describe('the list', () => {
    it('shows an empty state without satellites', async () => {
        await render({ satellites: [] });

        expect(document.body.textContent).toContain('satellites.empty.title');
        expect(document.querySelector('table')).toBeNull();
    });

    it('lists each satellite with its state, last job and the shares behind it', async () => {
        await render({
            satellites: [
                row(),
                row({
                    id: 2,
                    name: 'Garage',
                    state: 'waiting',
                    last_seen_at: null,
                    last_job: null,
                    shares: [],
                    token_last_used_at: null,
                }),
            ],
        });

        const rows = document.querySelectorAll('tbody tr');
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain('Keller');
        expect(rows[0].textContent).toContain('satellites.state.online');
        expect(rows[1].textContent).toContain('satellites.state.waiting');
        // The newest registered, never reported: no time after the state.
        expect(rows[1].textContent).not.toContain('satellites.state.waiting ·');
        expect(
            document.querySelector('#satellite-detail')?.textContent,
        ).toContain('Filme, Serien');
    });

    it('shows state by shape as well as colour', async () => {
        await render({
            satellites: [
                row(),
                row({ id: 2, name: 'B', state: 'stale' }),
                row({ id: 3, name: 'C', state: 'offline' }),
                row({ id: 4, name: 'D', state: 'revoked' }),
            ],
        });

        const shapes = [
            ...document.querySelectorAll('tbody .tr-state svg'),
        ].map((svg) => svg.firstElementChild?.tagName);
        expect(shapes).toEqual(['circle', 'path', 'rect', 'circle']);
    });

    it('opens the detail of the one chosen', async () => {
        await render({
            satellites: [row(), row({ id: 2, name: 'Garage', shares: [] })],
        });
        expect(
            document.querySelector('#satellite-detail')?.textContent,
        ).toContain('Filme, Serien');

        await click(
            [...document.querySelectorAll('a.tr-row-link')].find(
                (a) => a.textContent === 'Garage',
            ) ?? null,
        );

        expect(
            document.querySelector('#satellite-detail')?.textContent,
        ).toContain('satellites.no_shares');
    });

    it('follows the announcements of the satellites channel and reloads only the list', async () => {
        await render({ satellites: [row()] });

        const [channel, events, onEvent] = live.useLive.mock.calls[0] as [
            string,
            string[],
            () => void,
        ];
        expect(channel).toBe('satellites');
        expect(events).toEqual([
            '.satellite.status.changed',
            '.satellite.job.finished',
        ]);
        onEvent();
        expect(live.reloadSoon).toHaveBeenCalledWith(['satellites']);
    });

    it('does not ask the server on a timer of its own: the live connection or its poll does', async () => {
        vi.useFakeTimers();
        await render({ satellites: [row()], refresh_seconds: 10 });

        vi.advanceTimersByTime(60_000);

        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('shows how it stays current: live, or refreshing while there is no socket', async () => {
        await render({ satellites: [row()] });
        expect(
            document.querySelector('[data-live]')?.getAttribute('data-live'),
        ).toBe('live');
        void unmount(app!);
        app = undefined;

        live.useLive.mockReturnValueOnce({ status: () => 'failed' });
        await render({ satellites: [row()] });
        expect(
            document.querySelector('[data-live]')?.getAttribute('data-live'),
        ).toBe('polling');
    });

    it('moves the relative times on a timer, and stops it with the page', async () => {
        vi.useFakeTimers();
        const seen = new Date(Date.now() - 5_000).toISOString();
        await render({
            satellites: [row({ last_seen_at: seen })],
            refresh_seconds: 10,
        });
        const before = document.querySelector('#satellite-detail')?.textContent;

        vi.advanceTimersByTime(60_000);
        flushSync();
        expect(
            document.querySelector('#satellite-detail')?.textContent,
        ).not.toBe(before);

        void unmount(app!);
        app = undefined;
        expect(vi.getTimerCount()).toBe(0);
    });
});

describe('a probe job', () => {
    it('is sent from the row, and says so', async () => {
        const send = vi.fn(async () => new Response('{}', { status: 202 }));
        await render({ satellites: [row()], send });

        await click(button('satellites.probe_label'));

        expect((send.mock.calls[0] as unknown as [string])[0]).toBe(
            '/api/v1/app/satellites/1/probe',
        );
        expect(
            document.querySelector('[role="status"]')?.textContent,
        ).toContain('satellites.probe_sent');
        expect(inertia.router.reload).toHaveBeenCalled();
    });

    it('says when it was refused', async () => {
        const send = vi.fn(async () => new Response('{}', { status: 409 }));
        await render({ satellites: [row()], send });

        await click(button('satellites.probe_label'));

        expect(
            document.querySelector('[role="status"]')?.textContent,
        ).toContain('satellites.probe_revoked');
    });

    it('is not offered for a revoked satellite', async () => {
        await render({ satellites: [row({ state: 'revoked' })] });

        expect(button('satellites.probe_label')).toBeNull();
        expect(document.body.textContent).not.toContain('satellites.danger');
    });
});

describe('registering', () => {
    it('shows the token once, with a compose file that does not hold it', async () => {
        const send = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        satellite: row({
                            id: 9,
                            name: 'Garage',
                            state: 'waiting',
                        }),
                        plain_text: '9|tsr_SECRET',
                    }),
                    { status: 201 },
                ),
        );
        await render({ satellites: [], send });

        await click(button('satellites.register'));
        const input = document.querySelector(
            'form#tr-satellite-register input',
        ) as HTMLInputElement;
        input.value = 'Garage';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await settle();
        (
            document.querySelector(
                'form#tr-satellite-register',
            ) as HTMLFormElement
        ).requestSubmit();
        await settle();

        expect(document.querySelector('#h-sat-new')?.textContent).toContain(
            'satellites.issued',
        );
        expect(document.querySelector('code')?.textContent).toBe(
            '9|tsr_SECRET',
        );
        expect(document.querySelector('pre')?.textContent).toContain(
            'TESSERARR_SATELLITE_TOKEN_FILE',
        );
        expect(document.querySelector('pre')?.textContent).not.toContain(
            'tsr_SECRET',
        );
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['satellites'],
        });
    });

    it('copies what is shown', async () => {
        const copy = vi.fn(async (_text: string) => {});
        const send = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        satellite: row({ id: 9, name: 'Garage' }),
                        plain_text: '9|tsr_SECRET',
                    }),
                    { status: 201 },
                ),
        );
        await render({ satellites: [], send, copy });
        await click(button('satellites.register'));
        const input = document.querySelector(
            'form#tr-satellite-register input',
        ) as HTMLInputElement;
        input.value = 'Garage';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        (
            document.querySelector(
                'form#tr-satellite-register',
            ) as HTMLFormElement
        ).requestSubmit();
        await settle();

        await click(button('tokens.copy'));
        await click(button('satellites.copy_compose'));

        expect(copy.mock.calls[0]).toEqual(['9|tsr_SECRET']);
        expect(String(copy.mock.calls[1][0])).toContain(
            'image: docker.io/bstrausmann/tesserarr:0.1.0',
        );
    });

    it('shows the name error beside the field and issues nothing', async () => {
        const send = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        errors: {
                            name: [
                                'A satellite with this name exists already.',
                            ],
                        },
                    }),
                    { status: 422 },
                ),
        );
        await render({ satellites: [], send });
        await click(button('satellites.register'));
        const input = document.querySelector(
            'form#tr-satellite-register input',
        ) as HTMLInputElement;
        input.value = 'Garage';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await settle();
        (
            document.querySelector(
                'form#tr-satellite-register',
            ) as HTMLFormElement
        ).requestSubmit();
        await settle();

        expect(document.body.textContent).toContain(
            'A satellite with this name exists already.',
        );
        expect(document.querySelector('#h-sat-new')).toBeNull();
    });
});

describe('revoking', () => {
    it('asks first, then revokes and refreshes', async () => {
        const send = vi.fn(async () => new Response(null, { status: 204 }));
        await render({ satellites: [row()], send });

        await click(button('satellites.revoke'));
        expect(send).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain(
            'satellites.revoke_confirm',
        );

        await click(button('satellites.revoke_now'));

        expect(
            (send.mock.calls[0] as unknown as [string, RequestInit])[1].method,
        ).toBe('DELETE');
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['satellites'],
        });
    });

    it('keeps the dialog and says so when it fails', async () => {
        const send = vi.fn(async () => new Response('{}', { status: 500 }));
        await render({ satellites: [row()], send });

        await click(button('satellites.revoke'));
        await click(button('satellites.revoke_now'));

        expect(document.body.textContent).toContain('satellites.revoke_failed');
    });
});
