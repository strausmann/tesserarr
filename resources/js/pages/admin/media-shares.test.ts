// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn(), get: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: MediaShares } = await import('./MediaShares.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(
    props: Record<string, unknown>,
    shared: Record<string, unknown> = {},
) {
    // No translations: every label shows its key, which the tests look for.
    inertia.page.props = { translations: {}, errors: {}, ...shared };
    app = mount(MediaShares as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    for (const fn of Object.values(inertia.router)) {
        fn.mockReset();
    }
    // A request that succeeds calls its onSuccess / onFinish at once.
    for (const fn of [
        inertia.router.post,
        inertia.router.put,
        inertia.router.delete,
    ]) {
        fn.mockImplementation((..._args: unknown[]) => {
            const options = _args.at(-1) as {
                onSuccess?: () => void;
                onFinish?: () => void;
            };
            options.onSuccess?.();
            options.onFinish?.();
        });
    }
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

const shares = [
    {
        id: 1,
        name: 'Series',
        site_type: 'central',
        content_kind: 'series',
        root_path: '/srv/media/series',
        root_name: null,
        readable: true,
        forbidden: false,
    },
    {
        id: 2,
        name: 'Gone',
        site_type: 'central',
        content_kind: 'other',
        root_path: '/srv/media/gone',
        root_name: null,
        readable: false,
        forbidden: true,
    },
];

const button = (label: string) =>
    [...document.querySelectorAll('button')].find(
        (b) =>
            b.textContent?.trim() === label ||
            b.getAttribute('aria-label')?.startsWith(label),
    )!;

const inDialog = (label: string) =>
    [...document.querySelectorAll('[role="dialog"] button')].find(
        (b) => b.textContent?.trim() === label,
    )!;

describe('MediaShares', () => {
    it('lists the shares with their folder and marks one that cannot be read', async () => {
        await render({ shares });

        const rows = [...document.querySelectorAll('tbody tr')];
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain('Series');
        expect(rows[0].textContent).toContain('/srv/media/series');
        expect(rows[0].textContent).toContain('media_shares.site.central');
        expect(rows[0].textContent).not.toContain('media_shares.unreadable');
        expect(rows[1].textContent).toContain('media_shares.unreadable');
        // A share on a path that is forbidden today stays in the list and says so; the other does not.
        expect(rows[1].textContent).toContain('media_shares.forbidden');
        expect(rows[0].textContent).not.toContain('media_shares.forbidden');
    });

    it('shows the empty state and still offers to create a share', async () => {
        await render({ shares: [] });

        expect(document.querySelector('table')).toBeNull();
        expect(document.body.textContent).toContain('media_shares.empty.title');
        // A new share is made on its own page: the button is a link to it.
        const link = [...document.querySelectorAll('a')].find(
            (a) => a.textContent?.trim() === 'media_shares.create',
        )!;
        expect(new URL(link.href).pathname).toBe('/media-shares/new');
    });

    it('shows a satellite share by the name of its root, without a readability mark', async () => {
        await render({
            shares: [
                {
                    id: 3,
                    name: 'Cellar',
                    site_type: 'satellite',
                    content_kind: 'other',
                    root_path: null,
                    root_name: 'tv',
                    readable: false,
                    forbidden: false,
                },
            ],
        });

        const row = document.querySelector('tbody tr')!;
        expect(row.textContent).toContain('tv');
        expect(row.textContent).toContain('media_shares.site.satellite');
        expect(row.textContent).not.toContain('media_shares.unreadable');
    });

    it('shows what each share holds in its row', async () => {
        await render({ shares });

        const cells = [...document.querySelectorAll('tbody tr')].map(
            (row) => row.textContent,
        );
        expect(cells[0]).toContain('shares.kind.series');
        expect(cells[1]).toContain('shares.kind.other');
    });

    it('renames a share and sends only the name', async () => {
        await render({ shares });

        button('media_shares.rename').click();
        flushSync();
        const name = document.querySelector<HTMLInputElement>(
            '[role="dialog"] input',
        )!;
        expect(name.value).toBe('Series');
        // Only the name is offered: the folder is said to be fixed, and has no field.
        expect(document.querySelectorAll('[role="dialog"] input')).toHaveLength(
            1,
        );
        expect(document.body.textContent).toContain('media_shares.root_fixed');
        name.value = 'TV';
        name.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        inDialog('media_shares.save').dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        expect(inertia.router.put).toHaveBeenCalledWith(
            '/media-shares/1',
            { name: 'TV', content_kind: 'series' },
            expect.anything(),
        );
    });

    it('says why the server refused: on the page and at the name field', async () => {
        await render(
            { shares },
            {
                errors: {
                    share: 'The share is in use.',
                    name: 'The name is taken.',
                },
            },
        );

        expect(document.querySelector('[role="alert"]')?.textContent).toBe(
            'The share is in use.',
        );
        button('media_shares.rename').click();
        flushSync();
        expect(
            document.querySelector('[role="dialog"]')?.textContent,
        ).toContain('The name is taken.');
    });

    it('offers no removal in a row: it is in the danger zone of the page a row opens', async () => {
        await render(
            { shares },
            { permissions: ['shares.manage', 'grants.manage'] },
        );

        const names = [...document.querySelectorAll('button')].map(
            (b) => b.getAttribute('aria-label') ?? b.textContent ?? '',
        );
        expect(names.some((n) => n.includes('media_shares.remove'))).toBe(
            false,
        );
        // The row opens the rules page (the link in the title, and the chevron for a thumb).
        const links = [...document.querySelectorAll('a')].map(
            (a) => new URL(a.href).pathname,
        );
        expect(
            links.filter((p) => p === '/media-shares/1/grants'),
        ).toHaveLength(2);
    });

    describe('a role that manages shares but not grants', () => {
        const open = async () => {
            await render({ shares }, { permissions: ['shares.manage'] });
            button('media_shares.rename').click();
            flushSync();
        };
        const removeButton = () =>
            [
                ...document
                    .querySelector('#h-share-danger')!
                    .closest('section')!
                    .querySelectorAll('button'),
            ].filter((b) => b.textContent?.includes('media_shares.remove'));

        it('has no link to a rules page it cannot open, and the edit dialog holds the danger zone', async () => {
            await open();

            expect(
                [...document.querySelectorAll('a')].some((a) =>
                    a.href.endsWith('/grants'),
                ),
            ).toBe(false);
            expect(document.querySelector('#h-share-danger')).not.toBeNull();
        });

        it('asks before it removes the share, and removes exactly this one', async () => {
            await open();

            removeButton()[0].click();
            flushSync();
            expect(inertia.router.delete).not.toHaveBeenCalled();
            expect(document.body.textContent).toContain(
                'media_shares.remove_confirm.body',
            );

            // The question has Cancel and the removal itself.
            removeButton().at(-1)!.click();

            expect(inertia.router.delete).toHaveBeenCalledWith(
                '/media-shares/1',
                expect.anything(),
            );
        });
    });

    it('keeps the link to the rules for a role that manages grants', async () => {
        await render(
            { shares },
            { permissions: ['shares.manage', 'grants.manage'] },
        );

        expect(
            [...document.querySelectorAll('a')].some((a) =>
                a.href.endsWith('/media-shares/1/grants'),
            ),
        ).toBe(true);
        expect(document.querySelector('#h-share-danger')).toBeNull();
    });
});
