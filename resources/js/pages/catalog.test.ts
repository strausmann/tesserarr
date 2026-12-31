// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/catalog' },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: Catalog } = await import('./Catalog.svelte');

let app: ReturnType<typeof mount> | undefined;

function entry(name: string, extra: Record<string, unknown> = {}) {
    return {
        name,
        path: name,
        visibility: 'full',
        size_bytes: 1500,
        entry_count: 3,
        child_folder_count: 0,
        mtime: null,
        rule: null,
        ...extra,
    };
}

function level(entries: unknown[], extra: Record<string, unknown> = {}) {
    return {
        entries,
        total: entries.length,
        next_cursor: null,
        previous_cursor: null,
        letters: ['a', 'b'],
        share: { id: 1, name: 'Series' },
        path: '',
        ...extra,
    };
}

const fetched: string[] = [];

function serve(answers: (url: string) => { status?: number; body: unknown }) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            fetched.push(String(url));
            const { status = 200, body } = answers(String(url));

            return new Response(JSON.stringify(body), { status });
        }),
    );
}

async function render(props: Record<string, unknown>) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(Catalog as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
    await new Promise((resolve) => setTimeout(resolve, 0));
    flushSync();
}

function click(selector: string, index = 0) {
    (document.querySelectorAll(selector)[index] as HTMLElement).click();
}

beforeEach(() => {
    history.replaceState(null, '', '/catalog');
    document.body.innerHTML = '';
    fetched.length = 0;
    localStorage.clear();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    vi.unstubAllGlobals();
});

describe('Catalog page', () => {
    // The empty state says what is true of Plex (derived from the props and the answer of the libraries, never assumed).
    const plexAnswer = (servers: unknown[]) => ({ body: { servers } });
    const server = (
        extra: Record<string, unknown> = {},
        libraries: unknown[] = [],
    ) => ({
        connection: { id: 1, name: 'Plex Home', slug: 'plex-home' },
        libraries,
        error: null,
        ...extra,
        ...(libraries.length ? {} : {}),
    });
    const plexProps = {
        can_open: true,
        servers: [{ slug: 'plex-home', name: 'Plex Home' }],
    };

    it('says Plex is connected and offers only the media share when Plex answers with no library and nothing is shared', async () => {
        serve(() => plexAnswer([server()]));
        await render({
            shares: [],
            sees_all: true,
            keeps_rules: true,
            plex: plexProps,
        });

        expect(fetched).toEqual(['/api/v1/app/catalog/plex-libraries']);
        expect(document.body.textContent).toContain(
            'catalog.empty.plex_connected',
        );
        expect(document.body.textContent).not.toContain(
            'catalog.empty.body_keeper',
        );
        expect(document.querySelector('a[href$="/connections"]')).toBeNull();
        expect(
            document.querySelector('a[href$="/media-shares"]'),
        ).not.toBeNull();
    });

    it('shows the Plex libraries grouped by server, with the type, when Plex holds some', async () => {
        serve(() =>
            plexAnswer([
                server({}, [
                    { id: '1:1', title: 'Films', type: 'movie' },
                    { id: '1:2', title: 'Odd one', type: 'clips' },
                ]),
                server(
                    {
                        connection: {
                            id: 2,
                            name: 'Plex Guest',
                            slug: 'plex-guest',
                        },
                    },
                    [{ id: '2:1', title: 'Shows', type: 'show' }],
                ),
            ]),
        );
        await render({
            shares: [],
            sees_all: true,
            keeps_rules: true,
            plex: {
                can_open: true,
                servers: [
                    { slug: 'plex-home', name: 'Plex Home' },
                    { slug: 'plex-guest', name: 'Plex Guest' },
                ],
            },
        });

        const names = [...document.querySelectorAll('.tr-plex-name')].map(
            (n) => n.textContent,
        );
        const titles = [...document.querySelectorAll('.tr-plex-title')].map(
            (n) => n.textContent,
        );
        expect(names).toEqual(['Plex Home', 'Plex Guest']);
        expect(titles).toEqual(['Films', 'Odd one', 'Shows']);
        expect(document.body.textContent).toContain('catalog.plex.type.movie');
        expect(document.body.textContent).toContain('clips');
        // Libraries are there: the page is not "empty", and it points at the missing share instead.
        expect(document.querySelector('h2.tr-empty-title')).toBeNull();
        expect(document.body.textContent).toContain('catalog.plex.share_hint');
    });

    it('says Plex cannot be read, and why, when it does not answer, and links the connection', async () => {
        serve(() => plexAnswer([server({ error: 'dns_failed' })]));
        await render({
            shares: [],
            sees_all: true,
            keeps_rules: true,
            plex: plexProps,
        });

        expect(document.body.textContent).toContain(
            'catalog.empty.plex_failed_title',
        );
        expect(document.body.textContent).toContain(
            'connections.error.dns_failed',
        );
        expect(document.body.textContent).not.toContain(
            'catalog.empty.plex_connected',
        );
        expect(
            document.querySelector('a[href$="/admin/connections/plex-home"]'),
        ).not.toBeNull();
        expect(document.querySelector('a[href$="/connections"]')).toBeNull();
    });

    it('says Plex cannot be read when the libraries request gets no answer', async () => {
        serve(() => ({ status: 500, body: {} }));
        await render({
            shares: [],
            sees_all: true,
            keeps_rules: true,
            plex: plexProps,
        });

        expect(document.body.textContent).toContain(
            'catalog.empty.plex_failed_title',
        );
        expect(document.body.textContent).toContain(
            'connections.error.unreachable',
        );
    });

    it.each([
        ['without a share', [] as { id: number; name: string }[]],
        ['next to the shares', [{ id: 1, name: 'Series' }]],
    ])(
        'says in place that there were too many requests, not that Plex cannot be read (%s)',
        async (_label, shares) => {
            serve((url) =>
                url.includes('plex-libraries')
                    ? { status: 429, body: {} }
                    : { body: level([entry('A')]) },
            );
            await render({
                shares,
                sees_all: true,
                keeps_rules: true,
                plex: plexProps,
            });

            expect(document.body.textContent).toContain('request.throttled');
            expect(document.body.textContent).not.toContain(
                'catalog.empty.plex_failed_title',
            );
        },
    );

    it('still offers to connect Plex when none is connected, and asks nothing', async () => {
        serve(() => plexAnswer([]));
        await render({
            shares: [],
            sees_all: true,
            keeps_rules: true,
            plex: { can_open: true, servers: [] },
        });

        expect(fetched).toEqual([]);
        expect(document.body.textContent).toContain(
            'catalog.empty.body_keeper',
        );
        expect(
            document.querySelector('a[href$="/connections"]'),
        ).not.toBeNull();
    });

    it('does not claim anything about Plex for an account that cannot read it', async () => {
        serve(() => plexAnswer([server()]));
        await render({
            shares: [],
            sees_all: false,
            keeps_rules: true,
            plex: plexProps,
        });

        expect(fetched).toEqual([]);
        expect(document.body.textContent).toContain(
            'catalog.empty.body_share_only',
        );
        expect(document.body.textContent).not.toContain(
            'catalog.empty.plex_connected',
        );
        expect(document.querySelector('a[href$="/connections"]')).toBeNull();
    });

    it('lists the libraries next to the shares, and names a server that cannot be read there', async () => {
        serve((url) =>
            url.includes('plex-libraries')
                ? plexAnswer([
                      server({}, [
                          { id: '1:1', title: 'Films', type: 'movie' },
                      ]),
                      server({
                          connection: { id: 2, name: 'Plex B', slug: 'plex-b' },
                          error: 'tls_failed',
                      }),
                  ])
                : { body: level([entry('A')]) },
        );
        await render({
            shares: [{ id: 1, name: 'Series' }],
            sees_all: true,
            plex: {
                can_open: false,
                servers: [
                    { slug: 'plex-home', name: 'Plex Home' },
                    { slug: 'plex-b', name: 'Plex B' },
                ],
            },
        });

        expect(document.querySelector('.tr-catalog-name')?.textContent).toBe(
            'A',
        );
        expect(document.querySelector('.tr-plex-title')?.textContent).toBe(
            'Films',
        );
        expect(document.body.textContent).toContain(
            'connections.error.tls_failed',
        );
        expect(
            document.querySelector('a[href*="/admin/connections"]'),
        ).toBeNull();
    });

    it('breaks a very long server name instead of widening the page', async () => {
        const long = 'p'.repeat(300);
        serve(() =>
            plexAnswer([
                server(
                    { connection: { id: 1, name: long, slug: 'plex-home' } },
                    [{ id: '1:1', title: 'x'.repeat(300), type: 'movie' }],
                ),
            ]),
        );
        await render({
            shares: [],
            sees_all: true,
            plex: {
                can_open: false,
                servers: [{ slug: 'plex-home', name: long }],
            },
        });

        expect(document.querySelector('.tr-plex-name')?.textContent).toBe(long);
        expect(
            document.querySelector('.tr-plex-title')?.textContent?.length,
        ).toBe(300);
    });

    it('shows the empty state with the two ways forward for the person who keeps the rules', async () => {
        serve(() => ({ body: level([]) }));
        await render({ shares: [], keeps_rules: true });

        expect(document.body.textContent).toContain('catalog.empty.title');
        expect(
            document.querySelector('a[href$="/connections"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('a[href$="/media-shares"]'),
        ).not.toBeNull();
        expect(fetched).toEqual([]);
    });

    it('offers a friend with nothing shared no link they could not use', async () => {
        serve(() => ({ body: level([]) }));
        await render({ shares: [], keeps_rules: false });

        expect(document.querySelectorAll('a[href]').length).toBe(0);
        expect(document.body.textContent).toContain('catalog.empty.body');
    });

    it('opens the share the friend list links to, and ignores one the account does not see', async () => {
        serve(() => ({ body: level([entry('A')]) }));
        history.replaceState(null, '', '/catalog?share=2');
        await render({
            shares: [
                { id: 1, name: 'Series' },
                { id: 2, name: 'Music' },
            ],
        });
        expect(fetched[0]).toContain('/shares/2/level');
        void unmount(app!);
        app = undefined;
        document.body.innerHTML = '';
        fetched.length = 0;

        history.replaceState(null, '', '/catalog?share=99');
        await render({ shares: [{ id: 1, name: 'Series' }] });
        expect(fetched[0]).toContain('/shares/1/level');
    });

    it('says nothing is in the catalogue, with a heading, when the share holds no folder', async () => {
        serve(() => ({ body: level([]) }));
        await render({
            shares: [{ id: 1, name: 'Series' }],
            keeps_rules: true,
        });

        expect(document.querySelector('h2.tr-empty-title')?.textContent).toBe(
            'catalog.empty.title',
        );
        expect(
            document.querySelector('a[href$="/media-shares"]'),
        ).not.toBeNull();
    });

    it('loads the first level of the first share and lists its titles', async () => {
        serve(() => ({
            body: level([
                entry('Alpha'),
                entry('Beta', {
                    visibility: 'path',
                    size_bytes: null,
                    entry_count: null,
                }),
            ]),
        }));
        await render({ shares: [{ id: 1, name: 'Series' }] });

        expect(fetched[0]).toBe('/api/v1/app/catalog/shares/1/level');
        const names = [...document.querySelectorAll('.tr-catalog-name')].map(
            (n) => n.textContent,
        );
        expect(names).toEqual(['Alpha', 'Beta']);
        // A folder the account sees by name only shows no size and no count.
        expect(
            document.querySelectorAll('.tr-catalog-item')[1].textContent,
        ).toContain('catalog.name_only');
    });

    it('counts one entry in the singular and sets the size off with a spaced dot', async () => {
        serve(() => ({
            body: level([entry('Alpha', { entry_count: 1 }), entry('Beta')]),
        }));
        await render({ shares: [{ id: 1, name: 'Series' }] });

        const lines = [
            ...document.querySelectorAll('.tr-catalog-item .tr-sub'),
        ].map((n) => n.textContent?.replace(/\s+/g, ' ').trim());
        expect(lines[0]).toMatch(/^catalog\.items_one · \S/);
        expect(lines[1]).toMatch(/^catalog\.items · \S/);
    });

    it('keeps a filter that is in use on screen when the window gets narrow', async () => {
        serve(() => ({ body: level([entry('Alpha')]) }));
        await render({ shares: [{ id: 1, name: 'Series' }] });

        const field = document.querySelector<HTMLInputElement>(
            '.tr-catalog-search input',
        )!;
        const hiddenWhenNarrow = () =>
            field
                .closest('.tr-catalog-search')!
                .classList.contains('tr-only-wide');
        expect(hiddenWhenNarrow()).toBe(true);

        field.focus();
        field.value = 'alp';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        expect(hiddenWhenNarrow()).toBe(false);
        field.blur();
        flushSync();
        expect(hiddenWhenNarrow()).toBe(false);

        // Emptied while it has the focus, it stays: a field must not vanish under the fingers.
        field.focus();
        field.value = '';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        expect(hiddenWhenNarrow()).toBe(false);
        field.blur();
        flushSync();
        expect(hiddenWhenNarrow()).toBe(true);
    });

    it('jumps to a letter on the server and replaces the list', async () => {
        serve((url) =>
            url.includes('starts_with=b')
                ? { body: level([entry('Beta')]) }
                : { body: level([entry('Alpha')]) },
        );
        await render({ shares: [{ id: 1, name: 'Series' }] });

        click('.tr-catalog-letter', 2);
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();

        expect(fetched.some((u) => u.includes('starts_with=b'))).toBe(true);
        expect(
            [...document.querySelectorAll('.tr-catalog-name')].map(
                (n) => n.textContent,
            ),
        ).toEqual(['Beta']);
    });

    it('appends the next page and hides the button when there is none', async () => {
        serve((url) =>
            url.includes('cursor=c1')
                ? { body: level([entry('Gamma')]) }
                : { body: level([entry('Alpha')], { next_cursor: 'c1' }) },
        );
        await render({ shares: [{ id: 1, name: 'Series' }] });

        click('button.tr-button');
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();

        expect(
            [...document.querySelectorAll('.tr-catalog-name')].map(
                (n) => n.textContent,
            ),
        ).toEqual(['Alpha', 'Gamma']);
        expect(document.querySelector('button.tr-button')).toBeNull();
    });

    it('opens a folder and climbs back through the path', async () => {
        serve((url) =>
            url.includes('path=Alpha')
                ? { body: level([entry('Alpha/S01', { path: 'Alpha/S01' })]) }
                : { body: level([entry('Alpha')]) },
        );
        await render({ shares: [{ id: 1, name: 'Series' }] });

        click('.tr-catalog-entry');
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();
        expect(
            document.querySelectorAll('.tr-catalog-crumbs button').length,
        ).toBe(2);

        click('.tr-catalog-crumbs button', 0);
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();
        expect(
            document.querySelectorAll('.tr-catalog-crumbs button').length,
        ).toBe(1);
    });

    it('says plainly that the folder may not be opened and does not show a list', async () => {
        serve(() => ({ status: 403, body: { error: 'forbidden' } }));
        await render({ shares: [{ id: 1, name: 'Series' }] });

        expect(
            document.querySelector('[role="status"]')?.textContent,
        ).toContain('catalog.error.forbidden');
    });

    it('keeps the chosen view in localStorage and reads it the next visit', async () => {
        serve(() => ({ body: level([entry('Alpha')]) }));
        localStorage.setItem('tesserarr.catalog.view', 'grid');
        await render({ shares: [{ id: 1, name: 'Series' }] });

        expect(
            document
                .querySelector('.tr-catalog-list')
                ?.getAttribute('data-view'),
        ).toBe('grid');

        click('[role="radio"]', 0);
        flushSync();
        await tick();
        expect(localStorage.getItem('tesserarr.catalog.view')).toBe('list');
    });

    it('starts at the letter of the address and writes the chosen one back', async () => {
        history.replaceState(null, '', '/catalog?ab=B');
        serve(() => ({ body: level([entry('Beta')]) }));
        await render({ shares: [{ id: 1, name: 'Series' }] });

        expect(fetched[0]).toContain('starts_with=b');

        click('.tr-catalog-letter', 1);
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();
        expect(location.search).toBe('?ab=A');

        click('.tr-catalog-letter', 0);
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();
        expect(location.search).toBe('');
    });

    it('loads the page before the first one in front of the list', async () => {
        serve((url) =>
            url.includes('cursor=p1')
                ? { body: level([entry('Alpha')]) }
                : { body: level([entry('Beta')], { previous_cursor: 'p1' }) },
        );
        await render({ shares: [{ id: 1, name: 'Series' }] });

        const previous = [
            ...document.querySelectorAll('button.tr-button'),
        ].find((b) =>
            b.textContent?.includes('catalog.previous'),
        ) as HTMLElement;
        previous.click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        flushSync();

        expect(
            [...document.querySelectorAll('.tr-catalog-name')].map(
                (n) => n.textContent,
            ),
        ).toEqual(['Alpha', 'Beta']);
    });

    it('warms a letter that is hovered, once the browser is idle', async () => {
        serve(() => ({ body: level([entry('Alpha')]) }));
        await render({ shares: [{ id: 1, name: 'Series' }] });
        fetched.length = 0;

        document
            .querySelectorAll('.tr-catalog-letter')[2]
            .dispatchEvent(new Event('pointerenter'));
        await new Promise((resolve) => setTimeout(resolve, 400));

        expect(fetched.some((u) => u.includes('starts_with=b'))).toBe(true);
    });

    // The magnifier of the top bar (Catalog-Phone.dc.html): the page reports a search over every share it sees.
    describe('the search of the top bar', () => {
        const hit = {
            share_id: 2,
            share_name: 'Films',
            path: 'Drama/Abendlicht',
            name: 'Abendlicht',
            size_bytes: 1500,
        };

        async function searchOnPage() {
            serve((url) =>
                url.includes('/catalog/search')
                    ? { body: { hits: [hit] } }
                    : { body: level([entry('Alpha')]) },
            );
            await render({
                shares: [
                    { id: 1, name: 'Series' },
                    { id: 2, name: 'Films' },
                ],
            });
            const { searchBar } = await import('@/lib/search-bar.svelte');

            return searchBar.source!;
        }

        it('reports a search that needs three characters and says what it finds', async () => {
            const source = await searchOnPage();

            expect(source.minLength).toBe(3);
            expect(source.label).toBe('search.catalog.label');
            const results = await source.lookup(
                'licht',
                new AbortController().signal,
            );
            expect(fetched.at(-1)).toBe('/api/v1/app/catalog/search?q=licht');
            expect(results).toEqual({
                truncated: false,
                results: [
                    {
                        key: '2:Drama/Abendlicht',
                        name: 'Abendlicht',
                        sub: 'Films · Drama/Abendlicht · 1.5 KB',
                    },
                ],
            });
        });

        it('opens the folder of a hit in its own share', async () => {
            const source = await searchOnPage();
            const answered = await source.lookup(
                'licht',
                new AbortController().signal,
            );
            const [result] = Array.isArray(answered)
                ? answered
                : answered.results;
            fetched.length = 0;

            source.onpick(result);
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(fetched).toEqual([
                '/api/v1/app/catalog/shares/2/level?path=Drama%2FAbendlicht',
            ]);
        });

        it('does nothing for a hit it did not hand out', async () => {
            const source = await searchOnPage();
            fetched.length = 0;

            source.onpick({ key: '9:Elsewhere', name: 'Elsewhere', sub: '' });
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(fetched).toEqual([]);
        });

        it('hides the field in the page on a phone: the magnifier is the one search there', async () => {
            await searchOnPage();

            expect(
                document.querySelector('.tr-catalog-search')?.className,
            ).toContain('tr-only-wide');
        });
    });
});
