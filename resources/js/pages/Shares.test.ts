// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ShareRow } from '@/lib/shares';

const english: Record<string, string> = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
);

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/shared' },
    router: { reload: vi.fn(), get: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Shares } = await import('./Shares.svelte');

let app: ReturnType<typeof mount> | undefined;

function row(id: number, over: Partial<ShareRow> = {}): ShareRow {
    return {
        id,
        name: `Share ${id}`,
        content_kind: 'series',
        folder_count: 3,
        total_size_bytes: 1_500_000,
        scope: 'everyone',
        new_since_last_visit: 0,
        last_changed_at: null,
        quality: null,
        ...over,
    };
}

async function render(shares: ShareRow[]) {
    inertia.page.props = { translations: english, locale: 'en', errors: {} };
    app = mount(Shares as Component<Record<string, unknown>>, {
        target: document.body,
        props: { shares },
    });
    flushSync();
    await tick();
}

// The text of the sum line as a browser shows it: the markup may wrap between
// two expressions, which is one space on screen.
const sumLine = () =>
    document.querySelector('.tr-shares-sum')?.textContent?.replace(/\s+/g, ' ');

const settle = async () => {
    for (let i = 0; i < 6; i++) {
        await tick();
        await Promise.resolve();
    }
    flushSync();
};

const names = () =>
    [...document.querySelectorAll('.tr-share-name')].map((a) =>
        a.textContent?.trim(),
    );
const sortButton = (label: string) =>
    [
        ...document.querySelectorAll<HTMLButtonElement>(
            '.tr-shares-sortbutton',
        ),
    ].find((b) => b.textContent?.startsWith(label))!;
const field = () => document.getElementById('shares-q') as HTMLInputElement;
const text = () => document.body.textContent?.replace(/\s+/g, ' ') ?? '';

async function type(value: string) {
    field().value = value;
    field().dispatchEvent(new Event('input', { bubbles: true }));
    await settle();
}

beforeEach(() => {
    document.body.innerHTML = '';
    window.localStorage.clear();
    vi.useFakeTimers();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    inertia.router.reload.mockReset();
});

afterEach(() => {
    if (app) void unmount(app);
    app = undefined;
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('the list', () => {
    it('shows one row per share with folders, size, quality, scope and what is new', async () => {
        await render([
            row(1, {
                name: 'Series',
                folder_count: 12,
                total_size_bytes: 1_500_000_000,
                scope: 'only_you',
                new_since_last_visit: 2,
            }),
        ]);

        const item = document.querySelector('.tr-share')!;
        expect(item.textContent).toContain('Series');
        expect(item.textContent).toContain('Folders');
        expect(item.textContent).toContain('12');
        expect(item.textContent).toContain('1.5 GB');
        expect(item.textContent).toContain('only for you');
        expect(item.textContent).toContain('2 new');
        expect(item.querySelector('.tr-share-dot')).not.toBeNull();
    });

    it('labels the count as folders and never as titles', async () => {
        await render([row(1, { content_kind: 'movies' })]);

        expect(text()).toContain('Folders');
        expect(text()).not.toMatch(/titles/i);
    });

    it('says the quality comes with the Plex assignment, until then', async () => {
        await render([row(1)]);

        expect(document.querySelector('.tr-share-later')?.textContent).toBe(
            'From the Plex assignment',
        );
    });

    it('links the name to the catalogue of that share', async () => {
        await render([row(7, { name: 'Series' })]);

        const link =
            document.querySelector<HTMLAnchorElement>('.tr-share-name')!;
        expect(new URL(link.href).pathname + new URL(link.href).search).toBe(
            '/catalog?share=7',
        );
        expect(link.getAttribute('aria-label')).toBe('Browse Series');
    });

    it('shows the empty state, and no search, when nothing is shared', async () => {
        await render([]);

        expect(text()).toContain('Nothing shared with you yet');
        expect(field()).toBeNull();
    });

    it('says how many folders are new since the last visit, in singular and plural, and says nothing for none', async () => {
        await render([row(1, { new_since_last_visit: 1 })]);
        expect(text()).toContain(
            'Since your last visit one folder has been added.',
        );
        void unmount(app!);
        document.body.innerHTML = '';

        await render([
            row(1, { new_since_last_visit: 2 }),
            row(2, { new_since_last_visit: 10_000 }),
        ]);
        expect(text()).toContain(
            'Since your last visit 10,002 folders have been added.',
        );
        void unmount(app!);
        document.body.innerHTML = '';

        await render([row(1)]);
        expect(text()).not.toContain('Since your last visit');
        expect(document.querySelector('.tr-share-dot')).toBeNull();
        expect(text()).toContain('nothing');
    });
});

describe('the sum line', () => {
    it('adds folders, sizes and new folders over the rows shown', async () => {
        await render([
            row(1, {
                folder_count: 5,
                total_size_bytes: 1_000_000_000,
                new_since_last_visit: 2,
            }),
            row(2, { folder_count: 3, total_size_bytes: 500_000_000 }),
        ]);

        expect(
            document
                .querySelector('.tr-shares-sum')
                ?.textContent?.replace(/\s+/g, ' ')
                .trim(),
        ).toBe('8 Folders · 1.5 GB · 2 new');
    });

    it('adds up only the rows a search keeps', async () => {
        await render([
            row(1, { name: 'A', folder_count: 5 }),
            row(2, { name: 'B', folder_count: 3 }),
        ]);
        inertia.router.reload.mockImplementation((options) =>
            options.onSuccess({ props: { matches: [2] } }),
        );

        await type('b');
        await vi.advanceTimersByTimeAsync(300);
        await settle();

        expect(sumLine()).toContain('3 Folders');
        expect(names()).toEqual(['B']);
    });

    it('writes very large sums in the biggest unit and 10,000 folders with the separator', async () => {
        await render([
            row(1, {
                folder_count: 10_000,
                total_size_bytes: 4_000_000_000_000_000,
            }),
            row(2, {
                folder_count: 0,
                total_size_bytes: 4_000_000_000_000_000,
            }),
        ]);

        expect(sumLine()).toContain('10,000 Folders');
        expect(sumLine()).toContain('8 PB');
    });
});

describe('sorting', () => {
    const rows = () => [
        row(1, { name: 'Series', folder_count: 12, total_size_bytes: 500 }),
        row(2, { name: 'Movies', folder_count: 40, total_size_bytes: 9000 }),
        row(3, { name: 'Music', folder_count: 7, total_size_bytes: 20 }),
    ];

    it('starts by name, A first, and marks the pressed button', async () => {
        await render(rows());

        expect(names()).toEqual(['Movies', 'Music', 'Series']);
        expect(sortButton('Name').getAttribute('aria-pressed')).toBe('true');
        expect(sortButton('Size').getAttribute('aria-pressed')).toBe('false');
    });

    it('sorts a column from the biggest and turns around on the second press', async () => {
        await render(rows());

        sortButton('Size').click();
        await settle();
        expect(names()).toEqual(['Movies', 'Series', 'Music']);
        expect(sortButton('Size').textContent).toContain('↓');

        sortButton('Size').click();
        await settle();
        expect(names()).toEqual(['Music', 'Series', 'Movies']);
        expect(sortButton('Size').textContent).toContain('↑');

        sortButton('Count').click();
        await settle();
        expect(names()).toEqual(['Movies', 'Series', 'Music']);
        expect(sortButton('Size').getAttribute('aria-pressed')).toBe('false');
    });
});

describe('the search', () => {
    it('asks the server for the matching shares after a pause, and only asks for them', async () => {
        await render([row(1), row(2)]);

        await type('dark');
        expect(inertia.router.reload).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(300);

        expect(inertia.router.reload).toHaveBeenCalledTimes(1);
        const options = inertia.router.reload.mock.calls[0][0];
        expect(options.data).toEqual({ q: 'dark' });
        expect(options.only).toEqual(['matches']);
        expect(options.preserveUrl).toBe(true);
    });

    it('keeps the figures of the first load, so a search never resets what is new', async () => {
        await render([
            row(1, { name: 'A', new_since_last_visit: 4 }),
            row(2, { name: 'B' }),
        ]);
        inertia.router.reload.mockImplementation((options) =>
            options.onSuccess({ props: { matches: [1] } }),
        );

        await type('a');
        await vi.advanceTimersByTimeAsync(300);
        await settle();

        expect(names()).toEqual(['A']);
        expect(document.querySelector('.tr-share')?.textContent).toContain(
            '4 new',
        );
    });

    it('shows a word for a search nothing matched, and everything again when it is cleared', async () => {
        await render([row(1), row(2)]);
        inertia.router.reload.mockImplementation((options) =>
            options.onSuccess({ props: { matches: [] } }),
        );

        await type('zzz');
        await vi.advanceTimersByTimeAsync(300);
        await settle();
        expect(text()).toContain('Nothing matches “zzz”.');
        expect(names()).toEqual([]);

        document.querySelector<HTMLButtonElement>('.tr-shares-clear')!.click();
        await settle();
        expect(names()).toEqual(['Share 1', 'Share 2']);
        expect(field().value).toBe('');
        // Clearing is no search: the server is not asked.
        expect(inertia.router.reload).toHaveBeenCalledTimes(1);
    });

    it('treats a blank text as no search', async () => {
        await render([row(1)]);

        await type('   ');
        await vi.advanceTimersByTimeAsync(300);

        expect(inertia.router.reload).not.toHaveBeenCalled();
        expect(names()).toEqual(['Share 1']);
    });

    it('shows everything and says so when the answer did not come', async () => {
        await render([row(1), row(2)]);
        inertia.router.reload.mockImplementation((options) =>
            options.onError({}),
        );

        await type('x');
        await vi.advanceTimersByTimeAsync(300);
        await settle();

        expect(names()).toEqual(['Share 1', 'Share 2']);
        expect(text()).toContain(
            'The search did not work. The list shows everything.',
        );
    });

    it('takes the answer that Inertia calls an error because a message stands on a field', async () => {
        await render([row(1, { name: 'A' }), row(2, { name: 'B' })]);
        inertia.router.reload.mockImplementation((options) => {
            options.onBeforeUpdate({ props: { matches: [2] } });
            options.onError({ name: 'Refused before' });
        });

        await type('b');
        await vi.advanceTimersByTimeAsync(300);
        await settle();

        expect(names()).toEqual(['B']);
        expect(text()).not.toContain('The search did not work.');
    });

    it.each(['onNetworkError', 'onHttpException'])(
        'says so when the search gets no page back (%s)',
        async (handler) => {
            await render([row(1), row(2)]);
            inertia.router.reload.mockImplementation((options) =>
                options[handler]?.(new Error('offline')),
            );

            await type('x');
            await vi.advanceTimersByTimeAsync(300);
            await settle();

            expect(names()).toEqual(['Share 1', 'Share 2']);
            expect(text()).toContain('The search did not work.');
        },
    );

    it('shows everything again when a later search fails after an earlier one worked', async () => {
        await render([row(1, { name: 'A' }), row(2, { name: 'B' })]);
        inertia.router.reload.mockImplementationOnce((options) =>
            options.onSuccess({ props: { matches: [1] } }),
        );
        await type('a');
        await vi.advanceTimersByTimeAsync(300);
        await settle();
        expect(names()).toEqual(['A']);

        inertia.router.reload.mockImplementationOnce((options) =>
            options.onError({}),
        );
        await type('b');
        await vi.advanceTimersByTimeAsync(300);
        await settle();

        // Not the list of the search before: that one no longer belongs to what is typed.
        expect(names()).toEqual(['A', 'B']);
        expect(text()).toContain('The search did not work.');
    });

    it('drops the answer of an earlier search when a newer one was asked', async () => {
        await render([row(1, { name: 'A' }), row(2, { name: 'B' })]);
        const answers: Array<(ids: number[]) => void> = [];
        inertia.router.reload.mockImplementation((options) => {
            answers.push((ids) =>
                options.onSuccess({ props: { matches: ids } }),
            );
        });

        await type('a');
        await vi.advanceTimersByTimeAsync(300);
        await type('b');
        await vi.advanceTimersByTimeAsync(300);
        answers[1]([2]);
        answers[0]([1]);
        await settle();

        expect(names()).toEqual(['B']);
    });
});

describe('breaking it', () => {
    it('wraps a name with no spaces and a one letter name, and keeps both', async () => {
        const long = 'W'.repeat(300);
        await render([row(1, { name: long }), row(2, { name: 'x' })]);

        expect(names()).toContain(long);
        expect(names()).toContain('x');
    });

    it('writes a share that was never read, not a date', async () => {
        await render([row(1, { last_changed_at: null })]);

        expect(text()).toContain('not read yet');
    });

    it('shows a share with 0 folders and 0 bytes without a dash or NaN', async () => {
        await render([row(1, { folder_count: 0, total_size_bytes: 0 })]);

        expect(text()).toContain('0 B');
        expect(text()).not.toMatch(/NaN|undefined|null/);
    });

    it('remembers the choice of list or tiles, as the catalogue does', async () => {
        await render([row(1)]);
        const tiles = [
            ...document.querySelectorAll<HTMLButtonElement>('[role=radio]'),
        ].find((b) => b.textContent?.trim() === 'Tiles')!;

        tiles.click();
        await settle();

        expect(
            document
                .querySelector('.tr-shares-list')
                ?.getAttribute('data-view'),
        ).toBe('grid');
        expect(window.localStorage.length).toBe(1);
    });
});

describe('the Plex link of a share (task 22c)', () => {
    it('words a link into the library "Open in Plex" and the opening page "Open Plex"', async () => {
        await render([
            row(1, {
                name: 'Movies',
                plex_url:
                    'https://app.plex.tv/desktop/#!/media/abc/com.plexapp.plugins.library?source=3',
            }),
            row(2, {
                name: 'Series',
                plex_url: 'https://app.plex.tv/desktop/',
            }),
            row(3, { name: 'Manual', plex_url: null }),
        ]);

        const links = [...document.querySelectorAll('a.tr-open-text')];
        expect(links.map((a) => a.textContent?.trim())).toEqual([
            'Open in Plex',
            'Open Plex',
        ]);
        expect(links.every((a) => a.getAttribute('target') === '_blank')).toBe(
            true,
        );
    });
});
