// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import {
    CACHE_PER_LEVEL,
    CACHE_SECONDS,
    LevelCache,
    LevelError,
    LevelLoader,
    Prefetcher,
    VIEW_KEY,
    formatBytes,
    levelUrl,
    mayPrefetch,
    neighbours,
    readLetter,
    readView,
    withLetter,
    writeView,
    searchCatalog,
    type LevelPage,
} from './catalog';

function page(name = 'A'): LevelPage {
    return {
        entries: [],
        total: 0,
        next_cursor: null,
        previous_cursor: null,
        letters: [name],
        share: { id: 1, name: 'S' },
        path: '',
    };
}

function answer(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), { status });
}

describe('levelUrl', () => {
    it('leaves out what is default and encodes the rest', () => {
        expect(levelUrl(3)).toBe('/api/v1/app/catalog/shares/3/level');
        expect(
            levelUrl(3, { path: 'Serien/Ä B', sort: 'name', startsWith: 'a' }),
        ).toBe(
            '/api/v1/app/catalog/shares/3/level?path=Serien%2F%C3%84+B&starts_with=a',
        );
        expect(
            levelUrl(3, { sort: 'size', cursor: 'x', filter: 'foo' }),
        ).toContain('sort=size');
    });
});

describe('LevelCache', () => {
    it('keeps an answer for 60 seconds and not longer', () => {
        let now = 0;
        const cache = new LevelCache(() => now);
        cache.put('1|', 'k', page());
        now = CACHE_SECONDS * 1000;
        expect(cache.get('k')).not.toBeNull();
        now = CACHE_SECONDS * 1000 + 1;
        expect(cache.get('k')).toBeNull();
        expect(cache.size).toBe(0);
    });

    it('holds at most six answers per level and drops the oldest, and levels do not compete', () => {
        const cache = new LevelCache();
        for (let i = 0; i < CACHE_PER_LEVEL + 2; i++)
            cache.put('1|', `a${i}`, page());
        cache.put('1|Serien', 'other', page());

        expect(cache.get('a0')).toBeNull();
        expect(cache.get('a1')).toBeNull();
        expect(cache.get('a2')).not.toBeNull();
        expect(cache.get('other')).not.toBeNull();
        expect(cache.size).toBe(CACHE_PER_LEVEL + 1);
    });

    it('moves an answer that is written again to the newest place', () => {
        const cache = new LevelCache();
        for (let i = 0; i < CACHE_PER_LEVEL; i++)
            cache.put('l', `k${i}`, page());
        cache.put('l', 'k0', page());
        cache.put('l', 'new', page());

        expect(cache.get('k0')).not.toBeNull();
        expect(cache.get('k1')).toBeNull();
    });
});

describe('LevelLoader', () => {
    it('asks once for the same level and answers the second time from the cache', async () => {
        const send = vi.fn(async () => answer(page()));
        const loader = new LevelLoader(send);

        await loader.load(1, { path: 'X' });
        await loader.load(1, { path: 'X' });

        expect(send).toHaveBeenCalledTimes(1);
    });

    it('turns a refusal into an error with its status and code, and caches nothing', async () => {
        const send = vi.fn(async () => answer({ error: 'forbidden' }, 403));
        const loader = new LevelLoader(send);

        await expect(loader.load(1, {})).rejects.toMatchObject({
            status: 403,
            code: 'forbidden',
        });
        await expect(loader.load(1, {})).rejects.toBeInstanceOf(LevelError);
        expect(send).toHaveBeenCalledTimes(2);
    });

    it('names the code "failed" when the refusal has no readable body', async () => {
        const loader = new LevelLoader(
            async () => new Response('<html>', { status: 502 }),
        );

        await expect(loader.load(1, {})).rejects.toMatchObject({
            status: 502,
            code: 'failed',
        });
    });
});

describe('neighbours', () => {
    it('gives the letters before and after the current one', () => {
        expect(neighbours(['A', 'B', 'C', 'D'], 'B')).toEqual(['A', 'C']);
        expect(neighbours(['A', 'B', 'C'], 'A')).toEqual(['B']);
        expect(neighbours(['A', 'B', 'C'], 'C')).toEqual(['B']);
    });

    it('starts with the first letter when none is chosen and gives nothing for no letters', () => {
        expect(neighbours(['A', 'B'], null)).toEqual(['A']);
        expect(neighbours([], null)).toEqual([]);
        expect(neighbours(['A'], 'Z')).toEqual(['A']);
    });
});

describe('mayPrefetch', () => {
    it('skips for data saving and for a hidden tab', () => {
        expect(mayPrefetch({ hidden: false })).toBe(true);
        expect(mayPrefetch({ hidden: true })).toBe(false);
        expect(mayPrefetch({ hidden: false, saveData: true })).toBe(false);
    });
});

describe('Prefetcher', () => {
    const now = (run: () => void) => {
        queueMicrotask(run);

        return 0 as unknown as ReturnType<typeof setTimeout>;
    };
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

    it('loads one level after the other, never two at once', async () => {
        // No clock: each request ends when the test says so, and the test looks at what has started
        // after every step. (A wait of a fixed 20 ms for three requests that took a timer tick each
        // was red on a busy machine: the chain of timers had not run through when the wait ended.)
        let running = 0;
        let most = 0;
        const finish: Array<() => void> = [];
        const send = vi.fn(
            () =>
                new Promise<Response>((resolve) => {
                    running++;
                    most = Math.max(most, running);
                    finish.push(() => {
                        running--;
                        resolve(answer(page()));
                    });
                }),
        );
        const prefetcher = new Prefetcher(
            new LevelLoader(send),
            () => ({ hidden: false }),
            now,
        );

        prefetcher.schedule(1, [
            { startsWith: 'a' },
            { startsWith: 'c' },
            { startsWith: 'd' },
        ]);

        for (const started of [1, 2, 3]) {
            // The next request starts only after the one before has ended: when this one is up, nothing
            // else has started, however long the others had to start (a few ticks are given to them).
            await vi.waitFor(() => expect(send).toHaveBeenCalledTimes(started));
            await settle();
            expect(send).toHaveBeenCalledTimes(started);
            expect(running).toBe(1);
            finish[started - 1]();
        }
        await vi.waitFor(() => expect(running).toBe(0));

        expect(send).toHaveBeenCalledTimes(3);
        expect(most).toBe(1);
    });

    it('cancels a running request and the ones that wait when a new jump comes', async () => {
        const signals: AbortSignal[] = [];
        const send = vi.fn(
            async (_url: string, init: { signal?: AbortSignal }) => {
                signals.push(init.signal as AbortSignal);
                await new Promise((resolve) => setTimeout(resolve, 10));

                return answer(page());
            },
        );
        const prefetcher = new Prefetcher(
            new LevelLoader(send),
            () => ({ hidden: false }),
            now,
        );

        prefetcher.schedule(1, [{ startsWith: 'a' }, { startsWith: 'b' }]);
        await settle();
        prefetcher.cancel();
        await new Promise((resolve) => setTimeout(resolve, 30));

        expect(signals[0].aborted).toBe(true);
        expect(send).toHaveBeenCalledTimes(1);
    });

    it('does nothing for a hidden tab or when data saving is on', async () => {
        const send = vi.fn(async () => answer(page()));
        const prefetcher = new Prefetcher(
            new LevelLoader(send),
            () => ({ hidden: true }),
            now,
        );

        prefetcher.schedule(1, [{ startsWith: 'a' }]);
        await new Promise((resolve) => setTimeout(resolve, 10));

        expect(send).not.toHaveBeenCalled();
    });

    it('skips a level that is cached already and stops on the first failure', async () => {
        const send = vi.fn(async () => answer({ error: 'forbidden' }, 403));
        const loader = new LevelLoader(send);
        loader.cache.put('1|', LevelLoader.key(1, { startsWith: 'a' }), page());
        const prefetcher = new Prefetcher(
            loader,
            () => ({ hidden: false }),
            now,
        );

        prefetcher.schedule(1, [
            { startsWith: 'a' },
            { startsWith: 'b' },
            { startsWith: 'c' },
        ]);
        await new Promise((resolve) => setTimeout(resolve, 10));

        expect(send).toHaveBeenCalledTimes(1);
    });

    it('replaces what waits when it is scheduled again', async () => {
        const send = vi.fn(async () => answer(page()));
        const later = (run: () => void) => setTimeout(run, 5);
        const prefetcher = new Prefetcher(
            new LevelLoader(send),
            () => ({ hidden: false }),
            later,
        );

        prefetcher.schedule(1, [{ startsWith: 'a' }]);
        prefetcher.schedule(1, [{ startsWith: 'z' }]);
        await new Promise((resolve) => setTimeout(resolve, 30));

        expect(send).toHaveBeenCalledTimes(1);
        expect((send.mock.calls[0] as unknown as [string])[0]).toContain(
            'starts_with=z',
        );
    });
});

describe('view in localStorage', () => {
    it('reads list unless grid was stored, and survives a browser that refuses storage', () => {
        expect(readView(null)).toBe('list');
        expect(readView({ getItem: () => 'grid' })).toBe('grid');
        expect(readView({ getItem: () => 'whatever' })).toBe('list');
        expect(
            readView({
                getItem: () => {
                    throw new Error('denied');
                },
            }),
        ).toBe('list');
    });

    it('writes under its key and does not fail when storage refuses', () => {
        const setItem = vi.fn();
        writeView({ setItem }, 'grid');
        expect(setItem).toHaveBeenCalledWith(VIEW_KEY, 'grid');
        expect(() =>
            writeView(
                {
                    setItem: () => {
                        throw new Error('full');
                    },
                },
                'list',
            ),
        ).not.toThrow();
        expect(() => writeView(null, 'list')).not.toThrow();
    });
});

describe('formatBytes', () => {
    it('writes sizes in the language of the page and a dash for no size', () => {
        expect(formatBytes(null, 'en')).toBe('–');
        expect(formatBytes(512, 'en')).toBe('512 B');
        expect(formatBytes(1_500_000, 'de')).toBe('1,5 MB');
        expect(formatBytes(2_000_000_000_000_000, 'en')).toBe('2 PB');
        expect(formatBytes(3_500_000_000_000_000_000, 'en')).toBe('3.5 EB');
        // Past the last unit the number grows, the unit stays.
        expect(formatBytes(2e21, 'en')).toBe('2,000 EB');
    });
});

describe('the letter in the address', () => {
    it('reads one letter or # and nothing else', () => {
        expect(readLetter('?ab=W')).toBe('w');
        expect(readLetter('?x=1&ab=%23')).toBe('#');
        expect(readLetter('?ab=WW')).toBeNull();
        expect(readLetter('?ab=1')).toBeNull();
        expect(readLetter('')).toBeNull();
    });

    it('sets and removes the letter and keeps the rest', () => {
        expect(withLetter('/catalog?x=1', 'w')).toBe('/catalog?x=1&ab=W');
        expect(withLetter('/catalog?ab=A#top', 'b')).toBe('/catalog?ab=B#top');
        expect(withLetter('/catalog?ab=A', null)).toBe('/catalog');
    });
});

describe('searchCatalog', () => {
    const hit = {
        share_id: 2,
        share_name: 'S',
        path: 'A/Licht',
        name: 'Licht',
        size_bytes: null,
    };

    it('asks the search route with the trimmed text, encoded, and carries the signal', async () => {
        const send = vi.fn().mockResolvedValue(answer({ hits: [hit] }));
        const controller = new AbortController();

        expect(await searchCatalog(' ä&b ', controller.signal, send)).toEqual({
            hits: [hit],
            truncated: false,
        });
        const [url, init] = send.mock.calls[0];
        expect(url).toBe('/api/v1/app/catalog/search?q=%C3%A4%26b');
        expect(init.signal).toBe(controller.signal);
        expect(init.credentials).toBe('same-origin');
        expect(init.headers['X-Requested-With']).toBe('tesserarr');
    });

    it('passes on that the server cut the hits off', async () => {
        const send = vi
            .fn()
            .mockResolvedValue(answer({ hits: [hit], truncated: true }));

        expect(
            await searchCatalog('licht', new AbortController().signal, send),
        ).toMatchObject({ truncated: true });
    });

    it('throws on a refusal, so the dialog says "failed" and not "no results"', async () => {
        for (const status of [403, 422, 429, 500]) {
            const send = vi.fn().mockResolvedValue(answer({}, status));
            await expect(
                searchCatalog('licht', new AbortController().signal, send),
            ).rejects.toMatchObject({ status });
        }
    });

    it('throws on an answer without a list, and on a network fault', async () => {
        await expect(
            searchCatalog(
                'licht',
                new AbortController().signal,
                vi.fn().mockResolvedValue(answer({ hits: 'x' })),
            ),
        ).rejects.toBeInstanceOf(LevelError);
        await expect(
            searchCatalog(
                'licht',
                new AbortController().signal,
                vi.fn().mockRejectedValue(new TypeError('offline')),
            ),
        ).rejects.toBeInstanceOf(TypeError);
    });
});
