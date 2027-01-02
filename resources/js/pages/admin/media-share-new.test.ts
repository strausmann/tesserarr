// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/media-shares/new' },
    router: { post: vi.fn(), visit: vi.fn(), get: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const api = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock('@/lib/app-api', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    appRequest: api.request,
}));

const { default: MediaShareNew } = await import('./MediaShareNew.svelte');

let app: ReturnType<typeof mount> | undefined;

const proposal = (over: Record<string, unknown> = {}) => ({
    connection: { slug: 'plex-main', name: 'Plex main' },
    error: null,
    libraries: [
        {
            key: '1',
            title: 'TV',
            type: 'show',
            suggested_kind: 'series',
            folders: [
                {
                    plex_path: '/data/media/tv',
                    local_path: '/srv/media-test/a',
                    source: 'readable',
                    state: 'readable',
                    existing_share: null,
                    suggested_name: 'TV',
                    name_state: 'ok',
                },
                {
                    plex_path: '/data/media/anime',
                    local_path: null,
                    source: 'none',
                    state: 'unmapped',
                    existing_share: null,
                    suggested_name: 'Anime',
                    name_state: 'ok',
                },
            ],
        },
    ],
    prefixes: [{ id: 5, from: '/data', to: '/srv' }],
    ...over,
});

const ok = (body: unknown) => ({
    ok: true,
    status: 200,
    json: async () => body,
});

async function render(props: Record<string, unknown>) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(MediaShareNew as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
    await vi.waitFor(() =>
        expect(document.body.textContent).not.toContain(
            'media_shares.plex.loading',
        ),
    );
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    api.request.mockReset();
    for (const fn of Object.values(inertia.router)) {
        fn.mockReset();
    }
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

const button = (label: string) =>
    [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === label,
    )!;
const boxes = () => [
    ...document.querySelectorAll<HTMLInputElement>(
        '.tr-plexrow input[type=checkbox]',
    ),
];

describe('MediaShareNew', () => {
    it('opens on the plex proposals when a server exists and offers nothing ticked', async () => {
        api.request.mockResolvedValue(ok(proposal()));
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        expect(document.body.textContent).toContain('Plex main');
        expect(document.body.textContent).toContain('/data/media/tv');
        expect(boxes().every((b) => !b.checked)).toBe(true);
        expect(
            (button('media_shares.plex.create') as HTMLButtonElement).disabled,
        ).toBe(true);
        expect(document.body.textContent).toContain(
            'media_shares.plex.nothing',
        );
    });

    it('opens on the manual form when there is no plex connection', async () => {
        await render({ connections: [], return: null, roots_limited: false });

        expect(document.querySelector('#tr-media-share-create')).not.toBeNull();
        expect(api.request).not.toHaveBeenCalled();
    });

    it('posts the manual form to /media-shares', async () => {
        await render({
            connections: [],
            return: '/first-run',
            roots_limited: false,
        });

        const [name, root] = [
            ...document.querySelectorAll<HTMLInputElement>(
                '#tr-media-share-create input[type=text], #tr-media-share-create input:not([type])',
            ),
        ];
        name.value = 'Films';
        name.dispatchEvent(new Event('input', { bubbles: true }));
        root.value = '/srv/media/films';
        root.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-media-share-create')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );

        expect(inertia.router.post).toHaveBeenCalledWith(
            '/media-shares',
            {
                name: 'Films',
                site_type: 'central',
                root_path: '/srv/media/films',
                content_kind: 'other',
                // The way back of the guided setup travels with the form; the server checks it.
                return: '/first-run',
            },
            expect.anything(),
        );
    });

    it('notes while typing that a folder lies in or above a share, and still posts', async () => {
        await render({
            connections: [],
            return: null,
            roots_limited: false,
            shares: [{ name: 'Films', root_path: '/srv/media/films' }],
        });
        const root = [
            ...document.querySelectorAll<HTMLInputElement>(
                '#tr-media-share-create input[type=text], #tr-media-share-create input:not([type])',
            ),
        ][1];
        const type = (path: string) => {
            root.value = path;
            root.dispatchEvent(new Event('input', { bubbles: true }));
            flushSync();
        };
        const noted = () =>
            document.body.textContent!.includes(
                'media_shares.plex.hint.overlaps_share',
            );

        for (const path of ['/srv/media/films/Action', '//srv/media/']) {
            type(path);
            expect(noted(), path).toBe(true);
        }
        // The same folder is refused by the server, a neighbour is none of its business.
        for (const path of [
            '',
            '/srv/media/films/',
            '/srv/media/films-4k',
            'srv/media',
        ]) {
            type(path);
            expect(noted(), path).toBe(false);
        }

        // The note shares the block of its field: empty, it adds no gap to the form.
        const status = document.querySelector(
            '#tr-media-share-create p[role=status]',
        )!;
        expect(status.parentElement!.contains(root)).toBe(true);
        expect(status.parentElement!.id).not.toBe('tr-media-share-create');
        expect(status.classList.contains('mt-2')).toBe(false);

        type('/srv/media');
        document
            .querySelector<HTMLFormElement>('#tr-media-share-create')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );
        expect(inertia.router.post).toHaveBeenCalled();
    });

    it('sends no return field when the page was not opened from the setup', async () => {
        await render({ connections: [], return: null, roots_limited: false });

        document
            .querySelector<HTMLFormElement>('#tr-media-share-create')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );

        expect(inertia.router.post.mock.calls[0][1]).not.toHaveProperty(
            'return',
        );
    });

    describe('with the keyboard open', () => {
        const rectOf = (el: HTMLElement, top: number, bottom: number) =>
            vi
                .spyOn(el, 'getBoundingClientRect')
                .mockReturnValue({ top, bottom } as DOMRect);

        async function focusField(top: number, bottom: number) {
            await render({
                connections: [],
                return: null,
                roots_limited: false,
            });
            const field = document.querySelector<HTMLInputElement>(
                '#tr-media-share-create input',
            )!;
            rectOf(field, top, bottom);
            vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(400);
            field.focus();
            field.dispatchEvent(new Event('focusin', { bubbles: true }));
        }

        it('scrolls a field below the visible area into sight', async () => {
            const scroll = vi
                .spyOn(window, 'scrollBy')
                .mockImplementation(() => {});
            await focusField(500, 550);

            expect(scroll).toHaveBeenCalled();
            expect(scroll.mock.calls[0][0]).toMatchObject({
                top: expect.any(Number),
            });
            expect(
                (scroll.mock.calls[0][0] as ScrollToOptions).top,
            ).toBeGreaterThan(0);
        });

        it('leaves the page alone for a field that is in sight', async () => {
            const scroll = vi
                .spyOn(window, 'scrollBy')
                .mockImplementation(() => {});
            await focusField(40, 90);

            expect(scroll).not.toHaveBeenCalled();
        });

        it('ignores focus outside of the form', async () => {
            const scroll = vi
                .spyOn(window, 'scrollBy')
                .mockImplementation(() => {});
            await render({
                connections: [],
                return: null,
                roots_limited: false,
            });
            const outside = document.createElement('button');
            document.body.append(outside);
            rectOf(outside, 900, 950);
            outside.focus();
            outside.dispatchEvent(new Event('focusin', { bubbles: true }));

            expect(scroll).not.toHaveBeenCalled();
        });
    });

    it('shows the error of one server beside a working one, with a retry and the way to the manual form', async () => {
        api.request.mockImplementation(async (url: string) =>
            url.includes('plex-down')
                ? ok(
                      proposal({
                          connection: { slug: 'plex-down', name: 'Down' },
                          error: 'unreachable',
                          libraries: [],
                      }),
                  )
                : ok(proposal()),
        );
        await render({
            connections: [
                { id: 1, slug: 'plex-main', name: 'Plex main' },
                { id: 2, slug: 'plex-down', name: 'Down' },
            ],
            return: null,
            roots_limited: false,
        });

        expect(document.querySelectorAll('[role=alert]')).toHaveLength(1);
        expect(document.body.textContent).toContain('/data/media/tv');
        button('media_shares.plex.by_hand').click();
        flushSync();
        expect(document.querySelector('#tr-media-share-create')).not.toBeNull();
    });

    it('imports the ticked row and leaves through the path the server answers with', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/import')
                ? {
                      ok: true,
                      status: 201,
                      json: async () => ({
                          created: 1,
                          shares: [],
                          redirect: '/first-run',
                      }),
                  }
                : method === 'POST' && url.endsWith('/check')
                  ? ok({
                        rows: [
                            {
                                state: 'readable',
                                name_state: 'ok',
                                existing_share: null,
                                local_path: '/srv/media-test/a',
                                source: 'identity',
                                pair: null,
                            },
                            {
                                state: 'unmapped',
                                name_state: 'ok',
                                existing_share: null,
                                local_path: null,
                                source: 'none',
                                pair: null,
                            },
                        ],
                    })
                  : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: '/first-run',
            roots_limited: false,
        });

        boxes()[0].click();
        flushSync();
        await vi.waitFor(
            () =>
                expect(
                    (button('media_shares.plex.create') as HTMLButtonElement)
                        .disabled,
                ).toBe(false),
            { timeout: 3000 },
        );
        button('media_shares.plex.create').click();
        await vi.waitFor(() =>
            expect(inertia.router.visit).toHaveBeenCalledWith('/first-run'),
        );

        const call = api.request.mock.calls.find((c) =>
            String(c[0]).endsWith('/import'),
        )!;
        expect(JSON.stringify(call[2])).toContain('/data/media/tv');
    });

    it('shows a lapsed sign-in with a link to the connection and no retry', async () => {
        api.request.mockResolvedValue(
            ok(proposal({ error: 'reauth_required', libraries: [] })),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: true,
        });

        expect(document.body.textContent).toContain(
            'media_shares.plex.error.reauth.title',
        );
        expect(document.body.textContent).toContain(
            'media_shares.new.roots_limited',
        );
        expect(button('media_shares.plex.retry')).toBeUndefined();
    });

    it('asks again after a retry and shows an empty server as an empty state', async () => {
        api.request
            .mockRejectedValueOnce(new Error('down'))
            .mockResolvedValue(ok(proposal({ libraries: [] })));
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        expect(document.body.textContent).toContain(
            'media_shares.plex.error.unreachable.title',
        );
        button('media_shares.plex.retry').click();
        await vi.waitFor(() =>
            expect(document.body.textContent).toContain(
                'media_shares.plex.none.title',
            ),
        );
    });

    it('sends what is typed, takes the answer of the server and offers a derived pair', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? ok({
                      rows: [
                          {
                              state: 'readable',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: '/srv/media-test/a',
                              source: 'manual',
                              pair: { from: '/data', to: '/srv/media-test' },
                          },
                          {
                              state: 'unmapped',
                              name_state: 'taken',
                              existing_share: null,
                              local_path: null,
                              source: 'none',
                              pair: null,
                          },
                      ],
                  })
                : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        boxes()[0].click();
        flushSync();
        const field = document.querySelector<HTMLInputElement>(
            '.tr-plexrow input[placeholder="/srv/…"]',
        )!;
        field.value = '/srv/media-test/a';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.waitFor(
            () =>
                expect(
                    document.querySelector('.tr-plexrow-derive'),
                ).not.toBeNull(),
            { timeout: 3000 },
        );

        expect(
            document.querySelector('.tr-plexrow-derive')!.textContent,
        ).toContain('/srv/media-test');
        const sent = api.request.mock.calls
            .filter((c) => String(c[0]).endsWith('/check'))
            .at(-1)!;
        expect(JSON.stringify(sent[2])).toContain('/srv/media-test/a');
    });

    const checked = (
        over: Record<string, unknown>,
        second: Record<string, unknown> = {},
    ) =>
        ok({
            rows: [
                {
                    state: 'readable',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: '/srv/media-test/a',
                    source: 'manual',
                    pair: null,
                    ...over,
                },
                {
                    state: 'readable',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: '/srv/media-test/b',
                    source: 'identity',
                    pair: null,
                    ...second,
                },
            ],
        });
    const inputs = (placeholder = true) => [
        ...document.querySelectorAll<HTMLInputElement>(
            placeholder
                ? '.tr-plexrow input[placeholder="/srv/…"]'
                : '.tr-plexrow-create input:not([type=radio])',
        ),
    ];
    const typeInto = (input: HTMLInputElement, value: string) => {
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
    };
    const create = () =>
        button('media_shares.plex.create') as HTMLButtonElement;
    const checks = () =>
        api.request.mock.calls.filter((c) => String(c[0]).endsWith('/check'));
    const oneServer = {
        connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
        return: null,
        roots_limited: false,
    };

    it('leaves a ticked row that turned out to be a share already editable, so that it does not block the others', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? checked({
                      state: 'already_share',
                      existing_share: 'Media',
                      local_path: '/srv/media',
                  })
                : ok(proposal()),
        );
        await render(oneServer);
        boxes()[0].click();
        boxes()[1].click();
        flushSync();
        typeInto(inputs()[0], '/srv/media');
        await vi.waitFor(() =>
            expect(
                document.querySelector('[data-state="already_share"]'),
            ).not.toBeNull(),
        );

        // Still to be corrected or taken out, with what was typed kept.
        expect(boxes()[0].disabled).toBe(false);
        expect(inputs()[0].disabled).toBe(false);
        expect(inputs()[0].value).toBe('/srv/media');
        boxes()[0].click();
        flushSync();
        await vi.waitFor(() => expect(create().disabled).toBe(false));
        // Unticked, the typed path stays editable.
        expect(inputs()[0].disabled).toBe(false);

        // Emptied to type anew, the row is not switched off under the cursor, nor when the server's answer for the
        // empty field says "already a share" again.
        const before = checks().length;
        typeInto(inputs()[0], '');
        expect(inputs()[0].disabled).toBe(false);
        expect(boxes()[0].disabled).toBe(false);
        await vi.waitFor(() => expect(inputs()[0].value).toBe('/srv/media'), {
            timeout: 3000,
        });
        expect(checks().length).toBeGreaterThan(before);
        expect(inputs()[0].disabled).toBe(false);
        expect(boxes()[0].disabled).toBe(false);
    });

    it('does not count a renamed row as one whose path was typed', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? checked({ source: 'readable' })
                : ok(proposal()),
        );
        await render(oneServer);
        boxes()[0].click();
        flushSync();
        await vi.waitFor(() => expect(checks()).toHaveLength(1));

        typeInto(inputs(false)[0], 'Series');
        await vi.waitFor(() => expect(checks()).toHaveLength(2), {
            timeout: 3000,
        });

        const sent = checks().at(-1)![2] as {
            rows: { local_path: string | null; name: string }[];
        };
        expect(sent.rows[0].name).toBe('Series');
        // Still worked out by the server: a pair corrected elsewhere moves this path too.
        expect(sent.rows[0].local_path).toBeNull();
    });

    it('keeps Create blocked until the check after an accepted pair is answered', async () => {
        let release: (value: unknown) => void = () => {};
        const pair = { from: '/data', to: '/srv/media-test' };
        const rows = () => ({
            rows: [
                {
                    state: 'readable',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: '/srv/media-test/a',
                    source: 'manual',
                    pair,
                },
                {
                    state: 'unmapped',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: null,
                    source: 'none',
                    pair: null,
                },
            ],
        });
        let checks = 0;
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/check')) {
                checks += 1;
                if (checks === 1) {
                    return ok(rows());
                }

                // The follow-up check with the accepted pair stays open until the test lets it go; the server
                // offers the pair again while the draft holds it, so the page settles.
                return new Promise((resolve) => {
                    release = () => resolve(ok(rows()));
                });
            }

            return ok(proposal());
        });
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const create = () =>
            button('media_shares.plex.create') as HTMLButtonElement;

        boxes()[0].click();
        flushSync();
        const field = document.querySelector<HTMLInputElement>(
            '.tr-plexrow input[placeholder="/srv/…"]',
        )!;
        field.value = '/srv/media-test/a';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.waitFor(
            () =>
                expect(
                    document.querySelector('.tr-plexrow-derive'),
                ).not.toBeNull(),
            { timeout: 3000 },
        );

        // The first answer is in, the row says readable, and the follow-up check is still to come.
        expect(create().disabled).toBe(true);
        await vi.waitFor(() => expect(checks).toBe(2), { timeout: 3000 });
        expect(create().disabled).toBe(true);

        release(null);
        await vi.waitFor(() => expect(create().disabled).toBe(false), {
            timeout: 3000,
        });
    });

    it('ignores the answer of a check that an edit has made stale', async () => {
        const answer = {
            rows: [
                {
                    state: 'readable',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: '/srv/media-test/a',
                    source: 'manual',
                    pair: null,
                },
                {
                    state: 'unmapped',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: null,
                    source: 'none',
                    pair: null,
                },
            ],
        };
        let checks = 0;
        let release: () => void = () => {};
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/check')) {
                checks += 1;
                if (checks === 1) {
                    // The first check stays open while the person edits again.
                    return new Promise((resolve) => {
                        release = () => resolve(ok(answer));
                    });
                }

                return ok(answer);
            }

            return ok(proposal());
        });
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const create = () =>
            button('media_shares.plex.create') as HTMLButtonElement;
        const type = (value: string) => {
            const field = document.querySelector<HTMLInputElement>(
                '.tr-plexrow input[placeholder="/srv/…"]',
            )!;
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
        };

        boxes()[0].click();
        flushSync();
        type('/srv/media-test/a');
        await vi.waitFor(() => expect(checks).toBe(1), { timeout: 3000 });
        type('/srv/media-test/ab');

        // The old answer arrives while the new check is still in its pause: it must not lift the block.
        release();
        await new Promise((resolve) => setTimeout(resolve, 100));
        expect(checks).toBe(1);
        expect(create().disabled).toBe(true);

        await vi.waitFor(() => expect(checks).toBe(2), { timeout: 3000 });
        await vi.waitFor(() => expect(create().disabled).toBe(false), {
            timeout: 3000,
        });
    });

    it('keeps Create blocked when the check after a change fails, and frees it with the next good one', async () => {
        const answer = (pair: unknown) => ({
            rows: [
                {
                    state: 'readable',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: '/srv/media-test/a',
                    source: 'manual',
                    pair,
                },
                {
                    state: 'unmapped',
                    name_state: 'ok',
                    existing_share: null,
                    local_path: null,
                    source: 'none',
                    pair: null,
                },
            ],
        });
        let checks = 0;
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/check')) {
                checks += 1;
                if (checks === 2) {
                    throw new Error('network');
                }

                return ok(
                    answer(
                        checks === 1
                            ? { from: '/data', to: '/srv/media-test' }
                            : null,
                    ),
                );
            }

            return ok(proposal());
        });
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const create = () =>
            button('media_shares.plex.create') as HTMLButtonElement;
        const type = (value: string) => {
            const field = document.querySelector<HTMLInputElement>(
                '.tr-plexrow input[placeholder="/srv/…"]',
            )!;
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
        };

        boxes()[0].click();
        flushSync();
        type('/srv/media-test/a');
        // Check 1 offers a pair, check 2 (the follow-up with it) fails.
        await vi.waitFor(() => expect(checks).toBe(2), { timeout: 3000 });
        await vi.waitFor(
            () =>
                expect(document.body.textContent).toContain(
                    'media_shares.plex.failed',
                ),
            { timeout: 3000 },
        );
        expect(create().disabled).toBe(true);

        // An edit asks again; the good answer frees Create and takes the message away.
        type('/srv/media-test/ab');
        await vi.waitFor(() => expect(create().disabled).toBe(false), {
            timeout: 3000,
        });
        expect(document.body.textContent).not.toContain(
            'media_shares.plex.failed',
        );
    });

    it('takes a path pasted into an empty field as typed and does not clear it', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? ok({
                      rows: [
                          {
                              state: 'readable',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: '/srv/media-test/a',
                              source: 'stored',
                              pair: null,
                          },
                          {
                              state: 'readable',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: '/srv/pasted/anime',
                              source: 'manual',
                              pair: null,
                          },
                      ],
                  })
                : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        // The second folder is unmapped: its field is empty.
        boxes()[1].click();
        flushSync();
        const field = document.querySelectorAll<HTMLInputElement>(
            '.tr-plexrow input[placeholder="/srv/…"]',
        )[1];
        field.value = '/srv/pasted/anime';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.waitFor(
            () =>
                expect(
                    api.request.mock.calls.some((c) =>
                        String(c[0]).endsWith('/check'),
                    ),
                ).toBe(true),
            { timeout: 3000 },
        );

        const sent = api.request.mock.calls
            .filter((c) => String(c[0]).endsWith('/check'))
            .at(-1)!;
        expect(JSON.stringify(sent[2])).toContain('/srv/pasted/anime');
        expect(field.value).toBe('/srv/pasted/anime');
    });

    it('refills an emptied field from the answer of the server instead of leaving it empty', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? ok({
                      rows: [
                          {
                              state: 'readable',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: '/srv/media-test/a',
                              source: 'stored',
                              pair: null,
                          },
                          {
                              state: 'unmapped',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: null,
                              source: 'none',
                              pair: null,
                          },
                      ],
                  })
                : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const field = document.querySelector<HTMLInputElement>(
            '.tr-plexrow input[placeholder="/srv/…"]',
        )!;

        boxes()[0].click();
        flushSync();
        field.value = '/srv/typed';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.value = '';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.waitFor(() => expect(field.value).toBe('/srv/media-test/a'), {
            timeout: 3000,
        });

        const sent = api.request.mock.calls
            .filter((c) => String(c[0]).endsWith('/check'))
            .at(-1)!;
        expect(JSON.stringify(sent[2])).toContain('"local_path":null');
    });

    it('frees the other row of a duplicate pair when one of them is unticked', async () => {
        const row = (state: string) => ({
            state,
            name_state: 'ok',
            existing_share: null,
            local_path: '/srv/media-test/a',
            source: 'stored',
            pair: null,
        });
        let checks = 0;
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/check')) {
                checks += 1;

                // Both ticked: the server sees one folder twice. After one is unticked, only one is left.
                return ok({
                    rows:
                        checks === 1
                            ? [
                                  row('duplicate_in_request'),
                                  row('duplicate_in_request'),
                              ]
                            : [row('readable'), row('readable')],
                });
            }

            return ok(proposal());
        });
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const create = () =>
            button('media_shares.plex.create') as HTMLButtonElement;

        boxes()[0].click();
        boxes()[1].click();
        flushSync();
        await vi.waitFor(() => expect(checks).toBe(1), { timeout: 3000 });
        await vi.waitFor(
            () =>
                expect(
                    document.querySelectorAll(
                        '.tr-plexrow[data-state="duplicate_in_request"]',
                    ).length,
                ).toBe(2),
            { timeout: 3000 },
        );
        expect(create().disabled).toBe(true);

        boxes()[1].click();
        flushSync();
        await vi.waitFor(() => expect(checks).toBe(2), { timeout: 3000 });
        await vi.waitFor(() => expect(create().disabled).toBe(false), {
            timeout: 3000,
        });
    });

    it('treats a field of spaces as empty and refills it from the answer', async () => {
        api.request.mockImplementation(async (url: string, method?: string) =>
            method === 'POST' && url.endsWith('/check')
                ? ok({
                      rows: [
                          {
                              state: 'readable',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: '/srv/media-test/a',
                              source: 'stored',
                              pair: null,
                          },
                          {
                              state: 'unmapped',
                              name_state: 'ok',
                              existing_share: null,
                              local_path: null,
                              source: 'none',
                              pair: null,
                          },
                      ],
                  })
                : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });
        const field = document.querySelector<HTMLInputElement>(
            '.tr-plexrow input[placeholder="/srv/…"]',
        )!;

        boxes()[0].click();
        flushSync();
        field.value = '   ';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.waitFor(() => expect(field.value).toBe('/srv/media-test/a'), {
            timeout: 3000,
        });
        const sent = api.request.mock.calls
            .filter((c) => String(c[0]).endsWith('/check'))
            .at(-1)!;
        expect(JSON.stringify(sent[2])).toContain('"local_path":null');
    });

    it('names the servers that were created when a later one fails', async () => {
        const row = {
            state: 'readable',
            name_state: 'ok',
            existing_share: null,
            local_path: '/srv/media-test/a',
            source: 'stored',
            pair: null,
        };
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/check')) {
                return ok({ rows: [row, { ...row, state: 'unmapped' }] });
            }
            if (method === 'POST' && url.includes('/plex-two/import')) {
                return {
                    ok: false,
                    status: 422,
                    json: async () => ({ reason: 'unreadable', rows: {} }),
                };
            }
            if (method === 'POST' && url.endsWith('/import')) {
                return ok({ created: 1, shares: [], redirect: null });
            }

            return ok(
                proposal({
                    connection: {
                        slug: url.includes('plex-two')
                            ? 'plex-two'
                            : 'plex-main',
                        name: 'x',
                    },
                }),
            );
        });
        await render({
            connections: [
                { id: 1, slug: 'plex-main', name: 'Plex main' },
                { id: 2, slug: 'plex-two', name: 'Plex two' },
            ],
            return: null,
            roots_limited: false,
        });
        const create = () =>
            button('media_shares.plex.create') as HTMLButtonElement;

        boxes()[0].click();
        boxes()[2].click();
        flushSync();
        await vi.waitFor(() => expect(create().disabled).toBe(false), {
            timeout: 3000,
        });
        create().click();

        await vi.waitFor(
            () =>
                expect(document.body.textContent).toContain(
                    'media_shares.plex.partial',
                ),
            { timeout: 3000 },
        );
        expect(document.body.textContent).not.toContain(
            'media_shares.plex.refused.unreadable',
        );
        expect(inertia.router.visit).not.toHaveBeenCalled();
    });

    it('shows the rows the server refused and nothing was left half done', async () => {
        api.request.mockImplementation(async (url: string, method?: string) => {
            if (method === 'POST' && url.endsWith('/import')) {
                return {
                    ok: false,
                    status: 422,
                    json: async () => ({
                        reason: 'rows',
                        rows: {
                            0: { state: 'forbidden_root', name_state: 'ok' },
                        },
                    }),
                };
            }
            if (method === 'POST') {
                return ok({
                    rows: [
                        {
                            state: 'readable',
                            name_state: 'ok',
                            existing_share: null,
                            local_path: '/srv/media-test/a',
                            source: 'stored',
                            pair: null,
                        },
                        {
                            state: 'unmapped',
                            name_state: 'ok',
                            existing_share: null,
                            local_path: null,
                            source: 'none',
                            pair: null,
                        },
                    ],
                });
            }
            return ok(proposal());
        });
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        boxes()[0].click();
        flushSync();
        await vi.waitFor(
            () =>
                expect(
                    (button('media_shares.plex.create') as HTMLButtonElement)
                        .disabled,
                ).toBe(false),
            { timeout: 3000 },
        );
        button('media_shares.plex.create').click();
        await vi.waitFor(() =>
            expect(document.body.textContent).toContain(
                'media_shares.plex.refused.rows',
            ),
        );

        expect(inertia.router.visit).not.toHaveBeenCalled();
        expect(
            document.querySelector('.tr-plexrow')!.getAttribute('data-state'),
        ).toBe('forbidden_root');
    });

    it('removes a remembered pair and asks the server again', async () => {
        api.request.mockImplementation(async (_url: string, method?: string) =>
            method === 'DELETE' ? ok({ prefixes: [] }) : ok(proposal()),
        );
        await render({
            connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
            return: null,
            roots_limited: false,
        });

        document
            .querySelector<HTMLButtonElement>('.tr-plexsrv-mem .tr-button')!
            .click();
        await vi.waitFor(() =>
            expect(api.request.mock.calls.some((c) => c[1] === 'DELETE')).toBe(
                true,
            ),
        );
    });
});
