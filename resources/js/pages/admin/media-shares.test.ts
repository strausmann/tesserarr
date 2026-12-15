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
    },
    {
        id: 2,
        name: 'Gone',
        site_type: 'central',
        content_kind: 'other',
        root_path: '/srv/media/gone',
        root_name: null,
        readable: false,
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
    });

    it('shows the empty state and still offers to create a share', async () => {
        await render({ shares: [] });

        expect(document.querySelector('table')).toBeNull();
        expect(document.body.textContent).toContain('media_shares.empty.title');
        expect(button('media_shares.create')).toBeDefined();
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
                },
            ],
        });

        const row = document.querySelector('tbody tr')!;
        expect(row.textContent).toContain('tv');
        expect(row.textContent).toContain('media_shares.site.satellite');
        expect(row.textContent).not.toContain('media_shares.unreadable');
    });

    it('creates a central share from the dialog and closes it', async () => {
        await render({ shares: [] });

        button('media_shares.create').click();
        flushSync();
        const fields = document.querySelectorAll<HTMLInputElement>(
            '[role="dialog"] input',
        );
        expect(fields).toHaveLength(2);
        fields[0].value = 'Films';
        fields[0].dispatchEvent(new Event('input', { bubbles: true }));
        fields[1].value = '/srv/media/films';
        fields[1].dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        inDialog('media_shares.create').dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );
        flushSync();

        expect(inertia.router.post).toHaveBeenCalledWith(
            '/media-shares',
            {
                name: 'Films',
                site_type: 'central',
                root_path: '/srv/media/films',
                content_kind: 'other',
            },
            expect.anything(),
        );
        expect(document.querySelector('[role="dialog"]')).toBeNull();
    });

    it('sends what a new share holds when it is chosen', async () => {
        await render({ shares: [] });

        button('media_shares.create').click();
        flushSync();
        const fields = document.querySelectorAll<HTMLInputElement>(
            '[role="dialog"] input',
        );
        fields[0].value = 'Music';
        fields[0].dispatchEvent(new Event('input', { bubbles: true }));
        fields[1].value = '/srv/media/music';
        fields[1].dispatchEvent(new Event('input', { bubbles: true }));
        [
            ...document.querySelectorAll<HTMLElement>(
                '[role="dialog"] [role=radio]',
            ),
        ]
            .find((b) => b.textContent?.trim() === 'shares.kind.music')!
            .click();
        flushSync();
        inDialog('media_shares.create').dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );
        flushSync();

        expect(inertia.router.post).toHaveBeenCalledWith(
            '/media-shares',
            expect.objectContaining({ content_kind: 'music' }),
            expect.anything(),
        );
    });

    it('shows what each share holds in its row', async () => {
        await render({ shares });

        const cells = [...document.querySelectorAll('tbody tr')].map(
            (row) => row.textContent,
        );
        expect(cells[0]).toContain('shares.kind.series');
        expect(cells[1]).toContain('shares.kind.other');
    });

    it('shows the refusal of the server under the field it is about', async () => {
        await render(
            { shares: [] },
            {
                errors: {
                    name: 'name taken',
                    root_path: 'cannot read',
                },
            },
        );

        button('media_shares.create').click();
        flushSync();

        const dialog = document.querySelector('[role="dialog"]')!;
        expect(dialog.textContent).toContain('name taken');
        expect(dialog.textContent).toContain('cannot read');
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

    it('removes a share only after asking', async () => {
        await render({ shares });

        button('media_shares.remove').click();
        flushSync();
        expect(inertia.router.delete).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain(
            'media_shares.remove_confirm.body',
        );

        inDialog('media_shares.remove').dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/media-shares/1',
            expect.anything(),
        );
    });
});
