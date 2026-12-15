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
});
