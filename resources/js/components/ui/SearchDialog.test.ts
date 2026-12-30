// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createRawSnippet, flushSync, mount, tick, unmount } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SearchDialog from './SearchDialog.svelte';

vi.mock('@inertiajs/svelte', () => ({
    page: {
        props: {
            translations: {
                'search.open': 'Open search',
                'field.clear': 'Clear input',
                'dialog.close': 'Close',
                'search.waiting': 'Searching …',
                'search.error': 'The search failed. Try again.',
                'search.count.one': 'One result',
                'search.count.other': ':count results',
                'search.empty': 'Nothing matches “:query”.',
                'search.short': 'Type at least :n characters.',
                'search.more':
                    'More than :count results. Type more to narrow the list.',
                'common.cancel': 'Cancel',
            },
        },
    },
}));

let app: ReturnType<typeof mount> | undefined;
const $ = (sel: string) => document.querySelector<HTMLElement>(sel);
const item = createRawSnippet((title: () => unknown) => ({
    render: () => `<span>${String(title())}</span>`,
}));

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    if (app) void unmount(app);
    app = undefined;
    vi.useRealTimers();
});

async function openWith(found: string[] | Error, wait = 250) {
    document.body.innerHTML = '';
    const onpick = vi.fn();
    const lookup = async () => {
        if (found instanceof Error) throw found;
        return found;
    };
    app = mount(SearchDialog, {
        target: document.body,
        props: { label: 'Search the shares', lookup, item, onpick },
    });
    $('button[aria-label="Open search"]')!.click();
    flushSync();
    await vi.advanceTimersByTimeAsync(0);
    await tick();
    const input = $('input[type=search]') as HTMLInputElement;
    input.value = 'mat';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await vi.advanceTimersByTimeAsync(wait);
    flushSync();

    return { input, onpick };
}

const escape = () =>
    document.activeElement!.dispatchEvent(
        new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        }),
    );

describe('SearchDialog', () => {
    it('opens with the focus in the search and announces the number of results', async () => {
        const { input } = await openWith(['Matrix', 'Mad Max']);
        expect(document.activeElement).toBe(input);
        expect($('[aria-live]')!.textContent?.trim()).toBe('2 results');
        expect(document.querySelectorAll('.tr-search-hit')).toHaveLength(2);
    });

    it('closes the list with the first Escape and the dialog with the second', async () => {
        await openWith(['Matrix']);
        escape();
        flushSync();
        expect($('.tr-search-results')).toBeNull();
        expect($('[role=dialog]')).not.toBeNull();
        escape();
        flushSync();
        expect($('[role=dialog]')).toBeNull();
        expect(document.activeElement?.getAttribute('aria-label')).toBe(
            'Open search',
        );
    });

    it('keeps the focus in the field on a tap on a result and picks it', async () => {
        const { input, onpick } = await openWith(['Matrix']);
        const hit = $('.tr-search-hit')!;
        const down = new PointerEvent('pointerdown', {
            bubbles: true,
            cancelable: true,
        });
        hit.dispatchEvent(down);
        expect(down.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(input);
        hit.click();
        flushSync();
        expect(onpick).toHaveBeenCalledWith('Matrix');
        expect($('[role=dialog]')).toBeNull();
    });

    it('says it is searching and claims nothing within the 250 ms', async () => {
        await openWith([], 249);
        expect($('.tr-search-waiting')!.textContent?.trim()).toBe(
            'Searching …',
        );
        expect($('.tr-search-empty')).toBeNull();
        expect($('[aria-live]')!.textContent?.trim()).toBe('');
        await vi.advanceTimersByTimeAsync(1);
        flushSync();
        expect($('.tr-search-empty')).not.toBeNull();
    });

    it('shows an error, not "no results", when the lookup fails', async () => {
        await openWith(new TypeError('Failed to fetch'));
        expect($('.tr-search-error')!.textContent?.trim()).toBe(
            'The search failed. Try again.',
        );
        expect($('.tr-search-empty')).toBeNull();
        expect($('[aria-live]')!.textContent?.trim()).toBe(
            'The search failed. Try again.',
        );
    });

    it('closes the list first also when the focus is on a result', async () => {
        await openWith(['Matrix']);
        $('.tr-search-hit')!.focus();
        escape();
        flushSync();
        expect($('[role=dialog]')).not.toBeNull();
        expect($('.tr-search-results')).toBeNull();
        escape();
        flushSync();
        expect($('[role=dialog]')).toBeNull();
    });

    it('says when nothing matches', async () => {
        await openWith([]);
        expect($('.tr-search-empty')!.textContent?.trim()).toBe(
            'Nothing matches “mat”.',
        );
        expect($('[aria-live]')!.textContent?.trim()).toBe(
            'Nothing matches “mat”.',
        );
    });

    it('announces a single result in the singular', async () => {
        await openWith(['Matrix']);
        expect($('[aria-live]')!.textContent?.trim()).toBe('One result');
    });

    const open = () => {
        $('button[aria-label="Open search"]')!.click();
        flushSync();
    };
    const type = (value: string) => {
        const input = $('input[type=search]') as HTMLInputElement;
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
    };
    const start = (
        props: {
            lookup: () => Promise<
                string[] | { results: string[]; truncated: boolean }
            >;
        } & Record<string, unknown>,
    ) => {
        document.body.innerHTML = '';
        app = mount(SearchDialog, {
            target: document.body,
            props: {
                label: 'Search the shares',
                item,
                onpick: vi.fn(),
                ...props,
            },
        });
    };

    it('comes back empty after it was closed before the answer', async () => {
        start({
            lookup: () => new Promise<string[]>(() => {}),
            hint: 'Type a name',
        });
        open();
        type('mat');
        await vi.advanceTimersByTimeAsync(100);
        $('[data-dialog-close]')!.click();
        flushSync();

        open();

        expect(($('input[type=search]') as HTMLInputElement).value).toBe('');
        expect($('.tr-search-hint')!.textContent?.trim()).toBe('Type a name');
        expect($('.tr-search-waiting')).toBeNull();
    });

    it('announces how many characters are still missing', async () => {
        start({ lookup: async () => [], minLength: 3 });
        open();
        type('ma');

        expect($('[aria-live]')!.textContent?.trim()).toBe(
            'Type at least 3 characters.',
        );
    });

    it('says that there are more hits than it shows, on screen and to a screen reader', async () => {
        start({
            lookup: async () => ({
                results: ['Matrix', 'Mad Max'],
                truncated: true,
            }),
        });
        open();
        type('mat');
        await vi.advanceTimersByTimeAsync(250);
        flushSync();

        expect(document.querySelectorAll('.tr-search-hit')).toHaveLength(2);
        expect($('.tr-search-more')!.textContent?.trim()).toBe(
            'More than 2 results. Type more to narrow the list.',
        );
        expect($('[aria-live]')!.textContent?.trim()).toBe(
            'More than 2 results. Type more to narrow the list.',
        );

        type('matr');
        expect($('.tr-search-more')).toBeNull();
    });

    it('shows a hit that leads nowhere as plain text, not as a button', async () => {
        const onpick = vi.fn();
        start({
            lookup: async () => ['Matrix', 'Mad Max'],
            onpick,
            selectable: (title: string) => title !== 'Matrix',
        });
        open();
        type('mat');
        await vi.advanceTimersByTimeAsync(250);
        flushSync();

        const hits = [...document.querySelectorAll('.tr-search-hit')];
        expect(hits.map((hit) => hit.tagName)).toEqual(['DIV', 'BUTTON']);
        (hits[0] as HTMLElement).click();
        flushSync();
        expect(onpick).not.toHaveBeenCalled();
        expect($('[role=dialog]')).not.toBeNull();
    });

    it('has the placeholder of the page in its field and closes with "Cancel"', async () => {
        start({ lookup: async () => [], placeholder: 'Title or year' });
        open();

        expect($('input[type=search]')!.getAttribute('placeholder')).toBe(
            'Title or year',
        );
        const cancel = $('[data-dialog-close]')!;
        expect(cancel.textContent?.trim()).toBe('Cancel');
        cancel.click();
        flushSync();
        expect($('[role=dialog]')).toBeNull();
    });

    it('aborts the question in flight when the page goes away', async () => {
        document.body.innerHTML = '';
        let signal: AbortSignal | undefined;
        const lookup = (_query: string, given: AbortSignal) => {
            signal = given;

            return new Promise<string[]>(() => {});
        };
        app = mount(SearchDialog, {
            target: document.body,
            props: {
                label: 'Search the shares',
                lookup,
                item,
                onpick: vi.fn(),
            },
        });
        $('button[aria-label="Open search"]')!.click();
        flushSync();
        await vi.advanceTimersByTimeAsync(0);
        const input = $('input[type=search]') as HTMLInputElement;
        input.value = 'mat';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(250);
        expect(signal?.aborted).toBe(false);

        void unmount(app);
        app = undefined;

        expect(signal?.aborted).toBe(true);
    });
});
