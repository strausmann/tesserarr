// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { delete: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Grants } = await import('./Grants.svelte');

let app: ReturnType<typeof mount> | undefined;
const calls: { url: string; method: string; body: unknown }[] = [];

function entry(name: string) {
    return {
        name,
        path: name,
        visibility: 'full',
        size_bytes: 10,
        entry_count: 1,
        child_folder_count: 0,
        mtime: null,
        rule: { state: 'none', users: [] },
    };
}

function server(
    overrides: Record<string, { status?: number; body: unknown }> = {},
) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init?: RequestInit) => {
            calls.push({
                url: String(url),
                method: init?.method ?? 'GET',
                body: init?.body ? JSON.parse(init.body as string) : undefined,
            });
            const key = `${init?.method ?? 'GET'} ${String(url).split('?')[0]}`;
            const hit = overrides[key];
            if (hit)
                return new Response(JSON.stringify(hit.body), {
                    status: hit.status ?? 200,
                });
            if (String(url).includes('/grants'))
                return new Response(
                    JSON.stringify({
                        rules: [
                            {
                                id: 9,
                                path: 'Serien',
                                audience: 'all',
                                username: null,
                                created_by: 'op',
                                created_at: null,
                                orphaned: false,
                            },
                        ],
                        total: 1,
                        next: null,
                    }),
                );

            return new Response(
                JSON.stringify({
                    entries: [entry('Alpha'), entry('Beta')],
                    total: 2,
                    next_cursor: null,
                    previous_cursor: null,
                    letters: [],
                    share: { id: 1, name: 'Series' },
                    path: '',
                }),
            );
        }),
    );
}

const wait = async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
    flushSync();
    await tick();
};

async function render(shared: Record<string, unknown> = {}) {
    inertia.page.props = { translations: {}, errors: {}, ...shared };
    app = mount(Grants as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            share: { id: 1, name: 'Series' },
            users: [{ id: 5, username: 'bob' }],
        },
    });
    flushSync();
    await wait();
    await wait();
}

const q = (selector: string) => document.querySelector(selector) as HTMLElement;

// Taking a rule away asks first (issue #282): the row's action opens the question, the button in it does the work.
async function confirmRemoval() {
    q('button[aria-label="grants.remove"]').click();
    await wait();
    const confirm = [
        ...document.querySelectorAll<HTMLButtonElement>(
            '[role="alert"] button',
        ),
    ].find((b) => b.textContent?.includes('grants.remove'))!;
    confirm.click();
    await wait();
}

beforeEach(() => {
    document.body.innerHTML = '';
    calls.length = 0;
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    vi.unstubAllGlobals();
});

describe('Grants page', () => {
    it('lists the rules and the folders of the first level', async () => {
        server();
        await render();

        expect(document.querySelectorAll('tbody tr').length).toBe(1);
        expect(document.querySelectorAll('.tr-grant-row').length).toBe(2);
        expect(
            document
                .querySelector('.tr-grant-row')
                ?.textContent?.replace(/\s+/g, ' '),
        ).toMatch(/\S · \S/);
    });

    it('ticks all visible folders and sends one bulk request for the chosen account', async () => {
        server({
            'POST /api/v1/app/shares/1/grants/bulk': {
                body: { changed: 2, unchanged: 0 },
            },
        });
        await render();

        q('input[aria-label="grants.select_all"]').click();
        flushSync();
        (document.querySelector('select') as HTMLSelectElement).value = '5';
        (document.querySelector('select') as HTMLSelectElement).dispatchEvent(
            new Event('change', { bubbles: true }),
        );
        flushSync();
        const give = [...document.querySelectorAll('button')].find((b) =>
            b.textContent?.includes('grants.give'),
        ) as HTMLButtonElement;
        give.click();
        await wait();

        const post = calls.find((c) => c.method === 'POST');
        expect(post?.body).toEqual({
            paths: ['Alpha', 'Beta'],
            action: 'grant',
            audience: 'user',
            user_id: 5,
        });
        expect(q('[role="status"]').textContent).toContain('grants.done');
    });

    it('says what the server refused with and keeps the selection', async () => {
        server({
            'POST /api/v1/app/shares/1/grants/bulk': {
                status: 422,
                body: { error: 'unknown_path' },
            },
        });
        await render();

        q('input[aria-label="grants.select_all"]').click();
        flushSync();
        (
            [...document.querySelectorAll('button')].find((b) =>
                b.textContent?.includes('grants.give'),
            ) as HTMLButtonElement
        ).click();
        await wait();

        expect(q('[role="status"]').textContent).toContain(
            'grants.error.unknown_path',
        );
        expect(document.body.textContent).toContain('grants.selected');
    });

    it('leaves the buttons off until something is ticked', async () => {
        server();
        await render();

        const give = [...document.querySelectorAll('button')].find((b) =>
            b.textContent?.includes('grants.give'),
        ) as HTMLButtonElement;
        expect(give.disabled).toBe(true);
    });

    it('asks before it removes a rule, and does nothing when the question is cancelled', async () => {
        server({ 'DELETE /api/v1/app/grants/9': { body: { removed: true } } });
        await render();

        q('button[aria-label="grants.remove"]').click();
        await wait();

        expect(q('[role="alert"]').textContent).toContain('grants.remove_ask');
        expect(calls.some((c) => c.method === 'DELETE')).toBe(false);

        const cancel = [
            ...document.querySelectorAll<HTMLButtonElement>(
                '[role="alert"] button',
            ),
        ].find((b) => b.textContent?.includes('common.cancel'))!;
        cancel.click();
        await wait();

        expect(document.querySelector('[role="alert"]')).toBeNull();
        expect(calls.some((c) => c.method === 'DELETE')).toBe(false);
    });

    it('removes a rule and loads the list again', async () => {
        server({ 'DELETE /api/v1/app/grants/9': { body: { removed: true } } });
        await render();

        await confirmRemoval();

        expect(
            calls.some(
                (c) => c.method === 'DELETE' && c.url.endsWith('/grants/9'),
            ),
        ).toBe(true);
        expect(q('[role="status"]').textContent).toContain('grants.removed');
    });

    it('says which rule keeps a folder visible after a removal', async () => {
        server({
            'DELETE /api/v1/app/grants/9': {
                body: {
                    removed: true,
                    still_visible: [
                        {
                            path: 'Serien/Alpha',
                            via_path: 'Serien',
                            via_audience: 'all',
                        },
                    ],
                },
            },
        });
        await render();

        await confirmRemoval();

        const status = q('[role="status"]').textContent;
        expect(status).toContain('grants.removed');
        expect(status).toContain('grants.still_visible');
    });

    it('says which folders had no rule and which stay visible after a bulk revoke', async () => {
        server({
            'POST /api/v1/app/shares/1/grants/bulk': {
                body: {
                    changed: 0,
                    unchanged: 2,
                    no_rule: ['Alpha', 'Beta'],
                    still_visible: [
                        {
                            path: 'Alpha',
                            via_path: '',
                            via_audience: 'user',
                        },
                    ],
                },
            },
        });
        await render();

        q('input[aria-label="grants.select_all"]').click();
        flushSync();
        (
            [...document.querySelectorAll('button')].find((b) =>
                b.textContent?.includes('grants.take'),
            ) as HTMLButtonElement
        ).click();
        await wait();

        const status = q('[role="status"]').textContent;
        expect(status).toContain('grants.no_rule');
        expect(status).toContain('grants.still_visible');
    });

    it('marks an orphaned rule and lets the operator reactivate or delete it', async () => {
        server({
            'GET /api/v1/app/shares/1/grants': {
                body: {
                    rules: [
                        {
                            id: 9,
                            path: 'Neu',
                            audience: 'all',
                            username: null,
                            created_by: 'op',
                            created_at: null,
                            orphaned: true,
                        },
                    ],
                    total: 1,
                    next: null,
                },
            },
            'POST /api/v1/app/grants/9/reactivate': {
                body: { reactivated: true },
            },
        });
        await render();

        expect(document.body.textContent).toContain('grants.orphaned');
        q('button[aria-label="grants.reactivate"]').click();
        await wait();

        expect(
            calls.some(
                (c) =>
                    c.method === 'POST' &&
                    c.url.endsWith('/grants/9/reactivate'),
            ),
        ).toBe(true);
        expect(q('[role="status"]').textContent).toContain(
            'grants.reactivated',
        );
        // Delete stays there, too.
        expect(q('button[aria-label="grants.remove"]')).not.toBeNull();
    });

    it('marks a rule of a locked account', async () => {
        server({
            'GET /api/v1/app/shares/1/grants': {
                body: {
                    rules: [
                        {
                            id: 9,
                            path: 'Serien',
                            audience: 'user',
                            username: 'bob',
                            created_by: 'op',
                            created_at: null,
                            orphaned: false,
                            user_locked: true,
                        },
                    ],
                    total: 1,
                    next: null,
                },
            },
        });
        await render();

        expect(document.body.textContent).toContain('grants.locked');
    });

    it('offers no reactivation for a rule that is not orphaned', async () => {
        server();
        await render();

        expect(q('button[aria-label="grants.reactivate"]')).toBeNull();
        expect(document.body.textContent).not.toContain('grants.orphaned');
    });

    it('queues a reread of the current folder and says when one runs already', async () => {
        server({
            'POST /api/v1/app/shares/1/rescan': {
                status: 202,
                body: { queued: true },
            },
        });
        await render();

        (
            [...document.querySelectorAll('button')].find((b) =>
                b.textContent?.includes('grants.rescan'),
            ) as HTMLButtonElement
        ).click();
        await wait();
        expect(q('[role="status"]').textContent).toContain(
            'grants.rescan.queued',
        );

        void unmount(app!);
        document.body.innerHTML = '';
        server({
            'POST /api/v1/app/shares/1/rescan': {
                status: 409,
                body: { error: 'scan_running' },
            },
        });
        await render();
        (
            [...document.querySelectorAll('button')].find((b) =>
                b.textContent?.includes('grants.rescan'),
            ) as HTMLButtonElement
        ).click();
        await wait();
        expect(q('[role="status"]').textContent).toContain(
            'grants.rescan.running',
        );
    });

    it('asks for the next rules once, however often "Load 50 more" is pressed before the answer', async () => {
        let answered = 0;
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string, init?: RequestInit) => {
                calls.push({
                    url: String(url),
                    method: init?.method ?? 'GET',
                    body: undefined,
                });
                if (String(url).includes('/grants')) {
                    answered++;
                    if (answered > 1)
                        await new Promise((resolve) => setTimeout(resolve, 20));

                    return new Response(
                        JSON.stringify({
                            rules: [
                                {
                                    id: 9 + answered,
                                    path: 'Serien',
                                    audience: 'all',
                                    username: null,
                                    created_by: 'op',
                                    created_at: null,
                                },
                            ],
                            total: 3,
                            next: answered === 1 ? ['Serien', 9] : null,
                        }),
                    );
                }

                return new Response(
                    JSON.stringify({
                        entries: [],
                        total: 0,
                        next_cursor: null,
                        previous_cursor: null,
                        letters: [],
                        share: { id: 1, name: 'Series' },
                        path: '',
                    }),
                );
            }),
        );
        await render();

        const more = () =>
            [...document.querySelectorAll('button')].find((b) =>
                b.textContent?.includes('catalog.more'),
            ) as HTMLButtonElement;
        more().click();
        more()?.click();
        await new Promise((resolve) => setTimeout(resolve, 60));
        flushSync();

        expect(calls.filter((c) => c.url.includes('after_path')).length).toBe(
            1,
        );
        expect(document.querySelectorAll('tbody tr').length).toBe(2);
    });
});

// The removal of a media share is never an action of a row (issue #282): it sits in the danger zone of this page.
describe('Grants page, removing the share', () => {
    const removeButton = () =>
        [...document.querySelectorAll('button')].find((b) =>
            b.textContent?.includes('media_shares.remove'),
        );

    beforeEach(() => inertia.router.delete.mockReset());

    it('asks before it removes the share, and then removes exactly this one', async () => {
        server();
        await render({ permissions: ['shares.manage'] });

        expect(q('#h-danger')).not.toBeNull();
        removeButton()!.click();
        flushSync();
        expect(inertia.router.delete).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain(
            'media_shares.remove_confirm.body',
        );

        const confirm = [
            ...document
                .querySelector('[role="dialog"]')!
                .querySelectorAll('button'),
        ].find((b) => b.textContent?.includes('media_shares.remove'))!;
        confirm.click();

        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/media-shares/1',
            expect.anything(),
        );
    });

    it('offers no removal without the permission to manage shares', async () => {
        server();
        await render({ permissions: ['grants.manage'] });

        expect(removeButton()).toBeUndefined();
    });
});
