// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetThrottledNotice } from '@/lib/throttled';

// Browsing a share on the page of its rules: search, filter, sorting, the path crumbs, more entries and what the
// page says when the server refuses. The rules and bulk actions are in grants.test.ts.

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
let urls: string[] = [];

type Answer = { status?: number; body?: unknown };

function entry(path: string) {
    return {
        name: path.split('/').pop(),
        path,
        visibility: 'full',
        size_bytes: 10,
        entry_count: 1,
        child_folder_count: 0,
        mtime: null,
        rule: { state: 'none', users: [] },
    };
}

const level = (entries: string[], nextCursor: string | null = null) => ({
    body: {
        entries: entries.map(entry),
        total: entries.length,
        next_cursor: nextCursor,
        previous_cursor: null,
        letters: [],
        share: { id: 1, name: 'Series' },
        path: '',
    },
});

/** Answers by what the address names; a level is asked at `/shares/1/level`. */
function server(answer: (url: URL) => Answer | undefined = () => undefined) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (input: string) => {
            urls.push(String(input));
            const url = new URL(String(input), 'https://tesserarr.example.org');
            const hit: Answer =
                answer(url) ??
                (url.pathname.endsWith('/grants')
                    ? { body: { rules: [], total: 0, next: null } }
                    : level(['Alpha']));

            return new Response(JSON.stringify(hit.body ?? {}), {
                status: hit.status ?? 200,
            });
        }),
    );
}

const isSearch = (url: URL) => url.pathname.endsWith('/search');
const isLevel = (url: URL) => url.pathname.endsWith('/level');

const wait = async (ms = 0) => {
    await new Promise((resolve) => setTimeout(resolve, ms));
    flushSync();
    await tick();
    await new Promise((resolve) => setTimeout(resolve, 0));
    flushSync();
};

async function render(props: Record<string, unknown> = {}) {
    app = mount(Grants as Component<Record<string, unknown>>, {
        target: document.body,
        props: { share: { id: 1, name: 'Series' }, users: [], ...props },
    });
    flushSync();
    await wait();
}

const names = () =>
    [...document.querySelectorAll('.tr-grant-row .tr-catalog-name')].map(
        (n) => n.textContent,
    );

function type(label: string, value: string): void {
    const input = document.querySelector<HTMLInputElement>(
        `input[aria-label="${label}"]`,
    )!;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

const search = (value: string) => type('grants.search_all', value);
const filter = (value: string) => type('grants.filter_level', value);

const button = (text: string) =>
    [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === text,
    )!;

/** The text of the search part: between the search field and the crumbs. */
const hits = () =>
    [...document.querySelectorAll('[aria-label="grants.hits"] button')].map(
        (b) => b.querySelector('.tr-catalog-name')?.textContent,
    );

const searches = () => urls.filter((u) => u.includes('/search'));
const levels = () => urls.filter((u) => u.includes('/level'));

beforeEach(() => {
    document.body.innerHTML = '';
    urls = [];
    inertia.page.props = { translations: {}, errors: {} };
    resetThrottledNotice();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    vi.unstubAllGlobals();
});

describe('searching the whole share', () => {
    it('asks from two characters on, once after the typing stops, and opens a hit', async () => {
        server((url) =>
            isSearch(url)
                ? {
                      body: {
                          hits: [{ path: 'Shows/Alpha', size_bytes: 2048 }],
                      },
                  }
                : undefined,
        );
        await render();

        search('a');
        await wait(300);
        expect(searches()).toHaveLength(0);

        search('al');
        search('alp');
        await wait(300);
        expect(searches()).toHaveLength(1);
        expect(hits()).toEqual(['Shows/Alpha']);

        document
            .querySelector<HTMLButtonElement>(
                '[aria-label="grants.hits"] button',
            )!
            .click();
        await wait();

        expect(levels().at(-1)).toContain('path=Shows%2FAlpha');
        expect(document.querySelector('[aria-label="grants.hits"]')).toBeNull();
    });

    it('takes the hits away when the search gets too short', async () => {
        server((url) =>
            isSearch(url)
                ? { body: { hits: [{ path: 'Alpha', size_bytes: 1 }] } }
                : undefined,
        );
        await render();
        search('al');
        await wait(300);
        expect(hits()).toHaveLength(1);

        search('a');
        await wait();

        expect(document.querySelector('[aria-label="grants.hits"]')).toBeNull();
    });

    it('says that nothing was found, and why a search failed', async () => {
        let status = 200;
        server((url) =>
            isSearch(url)
                ? status === 200
                    ? { body: { hits: [] } }
                    : { status, body: { error: 'unknown_path' } }
                : undefined,
        );
        await render();

        search('zz');
        await wait(300);
        expect(document.body.textContent).toContain(
            'catalog.empty.nothing_found',
        );

        status = 422;
        search('zzz');
        await wait(300);
        expect(document.body.textContent).toContain(
            'grants.error.unknown_path',
        );
    });
});

describe('browsing the share', () => {
    it('filters the level after the typing stops and says when nothing matches', async () => {
        server((url) =>
            isLevel(url) && url.searchParams.get('filter') === 'zz'
                ? level([])
                : undefined,
        );
        await render();
        const before = levels().length;

        filter('z');
        filter(' zz ');
        await wait(300);

        expect(levels()).toHaveLength(before + 1);
        expect(levels().at(-1)).toContain('filter=zz');
        expect(document.body.textContent).toContain(
            'catalog.empty.nothing_found',
        );
    });

    it('says that a folder is empty when there is no filter', async () => {
        server((url) => (isLevel(url) ? level([]) : undefined));
        await render();

        expect(document.body.textContent).toContain('grants.level.empty_body');
    });

    it('asks again when the sorting changes', async () => {
        server();
        await render();
        const sort = document.querySelector<HTMLSelectElement>(
            'select[aria-label="grants.sort"]',
        )!;

        sort.value = 'size';
        sort.dispatchEvent(new Event('change', { bubbles: true }));
        await wait();

        expect(levels().at(-1)).toContain('sort=size');
    });

    it('goes into a folder, shows the path and goes back along it', async () => {
        server((url) => {
            const path = url.searchParams.get('path') ?? '';

            return isLevel(url)
                ? level([path === '' ? 'Shows' : `${path}/Season`])
                : undefined;
        });
        await render();
        const open = () =>
            document.querySelector<HTMLButtonElement>(
                '.tr-grant-row .tr-catalog-entry',
            )!;

        open().click();
        await wait();
        open().click();
        await wait();
        const crumbs = () => [
            ...document.querySelectorAll<HTMLButtonElement>(
                '.tr-catalog-crumbs button',
            ),
        ];
        expect(crumbs().map((c) => c.textContent?.trim())).toEqual([
            'Series',
            'Shows',
            'Season',
        ]);
        expect(crumbs().at(-1)!.getAttribute('aria-current')).toBe('location');

        crumbs()[1].click();
        await wait();
        expect(names()).toEqual(['Season']);
        expect(crumbs()).toHaveLength(2);
        crumbs()[0].click();
        await wait();
        expect(names()).toEqual(['Shows']);
        expect(crumbs()[0].getAttribute('aria-current')).toBe('location');
    });

    it('adds the next entries to the list', async () => {
        server((url) =>
            isLevel(url)
                ? url.searchParams.get('cursor') === 'c2'
                    ? level(['Beta'])
                    : level(['Alpha'], 'c2')
                : undefined,
        );
        await render();

        button('catalog.more').click();
        await wait();

        expect(names()).toEqual(['Alpha', 'Beta']);
        expect(button('catalog.more')).toBeUndefined();
    });

    it('keeps the answer of the newest request when an older one comes later', async () => {
        let release: () => void = () => {};
        vi.stubGlobal(
            'fetch',
            vi.fn(async (input: string) => {
                const url = String(input);
                if (url.includes('/grants')) {
                    return new Response(
                        JSON.stringify({ rules: [], total: 0, next: null }),
                    );
                }
                if (url.includes('sort=size')) {
                    await new Promise<void>((resolve) => (release = resolve));

                    return new Response(JSON.stringify(level(['Old']).body));
                }

                return new Response(JSON.stringify(level(['New']).body));
            }),
        );
        await render();
        const sort = document.querySelector<HTMLSelectElement>(
            'select[aria-label="grants.sort"]',
        )!;
        const choose = (value: string) => {
            sort.value = value;
            sort.dispatchEvent(new Event('change', { bubbles: true }));
        };

        choose('size');
        await wait();
        choose('mtime');
        await wait();
        release();
        await wait();

        expect(names()).toEqual(['New']);
    });

    it.each([
        [403, 'catalog.error.forbidden'],
        [500, 'catalog.error.failed'],
    ])('says why a level could not be read (%i)', async (status, text) => {
        server((url) => (isLevel(url) ? { status } : undefined));
        await render();

        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            text,
        );
    });

    it('says nothing of its own for a rate limit', async () => {
        server((url) => (isLevel(url) ? { status: 429 } : undefined));
        await render();

        expect(document.body.textContent).not.toContain('catalog.error.');
    });

    it('says why the rules could not be read, and why a reread was refused', async () => {
        server((url) =>
            url.pathname.endsWith('/grants')
                ? { status: 500 }
                : url.pathname.endsWith('/rescan')
                  ? { status: 403 }
                  : undefined,
        );
        await render();
        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'grants.error.',
        );

        button('grants.rescan').click();
        await wait();

        expect(
            document.querySelector('[role="status"]')?.textContent,
        ).toContain('grants.error.');
    });
});

describe('the page of a share', () => {
    it('says when not every account is offered', async () => {
        server();
        await render({ users_truncated: true });

        expect(document.body.textContent).toContain('grants.users_truncated');
    });

    it('shows why the share could not be removed, and takes the question back', async () => {
        server();
        inertia.page.props = {
            translations: {},
            errors: { share: 'It still has rules.' },
            permissions: ['shares.manage'],
        };
        await render();
        expect(document.querySelector('.tr-error')?.textContent).toBe(
            'It still has rules.',
        );

        button('media_shares.remove').click();
        await wait();
        document
            .querySelector('[role="dialog"]')!
            .querySelectorAll<HTMLButtonElement>('.tr-dialog-footer button')[0]
            .click();
        await wait();

        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('lets the removal question go when the server has answered', async () => {
        server();
        inertia.page.props = {
            translations: {},
            errors: {},
            permissions: ['shares.manage'],
        };
        await render();
        button('media_shares.remove').click();
        await wait();
        document
            .querySelector('[role="dialog"]')!
            .querySelectorAll<HTMLButtonElement>('.tr-dialog-footer button')[1]
            .click();

        inertia.router.delete.mock.calls.at(-1)![1].onFinish();
        await wait();

        expect(document.querySelector('[role="dialog"]')).toBeNull();
    });

    it('names at most three folders that stay visible, and counts the rest', async () => {
        const left = (path: string) => ({
            path,
            via_path: '',
            via_audience: 'all',
        });
        server((url) =>
            url.pathname.endsWith('/grants/bulk')
                ? {
                      body: {
                          changed: 1,
                          unchanged: 0,
                          no_rule: [],
                          still_visible: ['a', 'b', 'c', 'd', ''].map(left),
                      },
                  }
                : undefined,
        );
        await render();
        document
            .querySelector<HTMLInputElement>(
                'input[aria-label="grants.select_all"]',
            )!
            .click();
        flushSync();

        button('grants.take').click();
        await wait();

        const status = document.querySelector('[role="status"]')!.textContent!;
        expect(status.match(/grants\.still_visible(?!_)/g)).toHaveLength(3);
        expect(status).toContain('grants.still_visible_more');
    });
});
