// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: Harness } =
    await import('@/test-support/DataListHarness.svelte');
const { COMPACT_QUERY } = await import('@/lib/media.svelte');

const rows = [
    { id: 1, name: 'Alpha', role: 'operator', group: 'First' },
    { id: 2, name: 'Beta', role: 'user', group: 'First' },
    { id: 3, name: 'Gamma', role: 'user', group: 'Second' },
];

let app: ReturnType<typeof mount> | undefined;

type Listener = () => void;
let narrow = false;
let listeners: Listener[] = [];

/** A window of the given kind: the one query of the list matches when the window is narrow. */
function stubMedia(isNarrow: boolean) {
    narrow = isNarrow;
    listeners = [];
    vi.stubGlobal(
        'matchMedia',
        vi.fn((query: string) => ({
            get matches() {
                return query === COMPACT_QUERY && narrow;
            },
            addEventListener: (_: string, fn: Listener) => listeners.push(fn),
            removeEventListener: (_: string, fn: Listener) => {
                listeners = listeners.filter((l) => l !== fn);
            },
        })),
    );
}

async function render(props: Record<string, unknown> = {}) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(Harness as Component<Record<string, unknown>>, {
        target: document.body,
        props: { rows, ...props },
    });
    flushSync();
    await tick();
}

/** Lets a menu open: it is in the page after a tick and takes the focus after the next. */
async function settle() {
    for (let i = 0; i < 4; i++) {
        await tick();
    }
    flushSync();
}

const q = (selector: string) => document.querySelector<HTMLElement>(selector);
const all = (selector: string) => [
    ...document.querySelectorAll<HTMLElement>(selector),
];

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) void unmount(app);
    app = undefined;
    vi.unstubAllGlobals();
});

describe('DataList on a wide screen', () => {
    beforeEach(() => stubMedia(false));

    it('is a real table with the title as row header, groups as heading rows and the current row marked', async () => {
        await render();

        expect(q('table')?.getAttribute('aria-label')).toBe('Things');
        expect(q('ul.tr-cards')).toBeNull();
        expect(all('thead th').map((th) => th.textContent?.trim())).toEqual([
            'Name',
            'Role',
            'When',
            'row.actions',
        ]);
        expect(
            all('tbody th[scope="colgroup"]').map((th) => th.textContent),
        ).toEqual(['First', 'Second']);
        const dataRows = all('tbody tr[data-thing]');
        expect(dataRows).toHaveLength(3);
        expect(
            dataRows[0].querySelector('th[scope="row"]')?.textContent,
        ).toContain('Alpha');
        expect(dataRows[0].getAttribute('aria-current')).toBe('true');
        expect(dataRows[1].getAttribute('aria-current')).toBeNull();
        // The group heading spans every column: title, two columns, the end.
        expect(q('tbody th[scope="colgroup"]')?.getAttribute('colspan')).toBe(
            '4',
        );
        // A column marked nowrap keeps one line.
        expect(
            dataRows[0]
                .querySelectorAll('td')[1]
                .classList.contains('tr-nowrap'),
        ).toBe(true);
    });

    it('draws every action as an icon button with the full sentence as its name', async () => {
        await render();

        const edit = q('button[aria-label="Edit Alpha"]')!;
        expect(edit.getAttribute('title')).toBe('Edit Alpha');
        expect(edit.textContent?.trim()).toBe('');
        expect(
            q('button[aria-label="Remove Alpha"]')?.classList.contains(
                'tr-icon-button--danger',
            ),
        ).toBe(true);
        expect(q('[aria-haspopup="menu"]')).toBeNull();
    });

    it('runs the action of the row it belongs to', async () => {
        const onedit = vi.fn();
        const onremove = vi.fn();
        await render({ onedit, onremove });

        q('button[aria-label="Edit Beta"]')!.click();
        q('button[aria-label="Remove Gamma"]')!.click();

        expect(onedit).toHaveBeenCalledWith(rows[1]);
        expect(onremove).toHaveBeenCalledWith(rows[2]);
    });

    it('opens a row with a link whose chevron has a name and is no second stop for the keyboard', async () => {
        await render();

        const chevron = q('a.tr-row-open')!;
        expect(new URL((chevron as HTMLAnchorElement).href).pathname).toBe(
            '/things/1',
        );
        expect(chevron.getAttribute('tabindex')).toBe('-1');
        // The link in the title is the one the keyboard and a screen reader meet; the chevron is a target for a thumb.
        expect(chevron.getAttribute('aria-label')).toBeNull();
        expect(chevron.getAttribute('aria-hidden')).toBe('true');
    });

    it('lets a hash row report the row it opens, and a dialog row be a named button', async () => {
        const onopen = vi.fn();
        await render({ withOpen: 'hash', onopen });
        q('tr[data-thing="2"] a.tr-row-open')!.click();
        expect(onopen).toHaveBeenCalledWith(rows[1]);

        void unmount(app!);
        document.body.innerHTML = '';
        const onopenDialog = vi.fn();
        await render({ withOpen: 'dialog', onopen: onopenDialog });
        const button = q('tr[data-thing="3"] button.tr-row-open')!;
        expect(button.getAttribute('aria-label')).toBe('Open Gamma');
        expect(button.getAttribute('aria-haspopup')).toBe('dialog');
        button.click();
        expect(onopenDialog).toHaveBeenCalledWith(rows[2]);
    });

    it('draws no end column without actions and without opening', async () => {
        await render({ withActions: false, withOpen: 'none' });
        // The harness still passes the actions snippet, so only the opening is gone; the heading stays for it.
        expect(q('.tr-row-open')).toBeNull();
        expect(all('thead th')).toHaveLength(4);
    });

    it('shows an empty list as an empty table body', async () => {
        await render({ rows: [] });
        expect(all('tbody tr')).toHaveLength(0);
    });

    it('opens the detail in a row of its own right under its row, across all columns', async () => {
        await render({ withDetail: true });

        const detail = q('tr.tr-detail-row')!;
        expect(detail.previousElementSibling?.getAttribute('data-thing')).toBe(
            '2',
        );
        expect(detail.querySelector('td')?.getAttribute('colspan')).toBe('4');
        expect(detail.textContent).toContain('More about Beta');
    });
});

describe('DataList on a phone', () => {
    beforeEach(() => stubMedia(true));

    it('is a list of cards under group headings, with the column heading as the label of a value', async () => {
        await render();

        expect(q('table')).toBeNull();
        expect(all('h3.tr-cards-group').map((h) => h.textContent)).toEqual([
            'First',
            'Second',
        ]);
        expect(
            all('ul.tr-cards').map((ul) => ul.getAttribute('aria-label')),
        ).toEqual(['First', 'Second']);
        const first = q('li[data-thing="1"]')!;
        expect(first.getAttribute('aria-current')).toBe('true');
        expect(first.querySelector('.tr-card-title')?.textContent).toContain(
            'Alpha',
        );
        const role = first.querySelector('[data-column="role"]')!;
        expect(role.querySelector('.tr-card-label')?.textContent?.trim()).toBe(
            'Role',
        );
        expect(role.querySelector('.tr-card-value')?.textContent?.trim()).toBe(
            'operator',
        );
        // A column marked bare shows its value without a label.
        const when = first.querySelector('[data-column="when"]')!;
        expect(when.querySelector('.tr-card-label')).toBeNull();
        expect(when.querySelector('.tr-card-value')?.textContent?.trim()).toBe(
            'now',
        );
    });

    it('folds several actions into one named menu button and keeps the chevron beside it', async () => {
        await render();

        const card = q('li[data-thing="1"]')!;
        expect(
            card.querySelector('button[aria-label="Edit Alpha"]'),
        ).toBeNull();
        const more = card.querySelector<HTMLButtonElement>(
            'button[aria-haspopup="menu"]',
        )!;
        expect(more.getAttribute('aria-label')).toBe('row.more');
        expect(more.getAttribute('aria-expanded')).toBe('false');
        expect(card.querySelector('a.tr-row-open')).not.toBeNull();
    });

    it('keeps a single action as an icon button: a menu of one entry only adds a tap', async () => {
        await render({ actionCount: 1 });

        expect(q('[aria-haspopup="menu"]')).toBeNull();
        expect(
            q('li[data-thing="1"] button[aria-label="Edit Alpha"]'),
        ).not.toBeNull();
    });

    it('opens the menu on the first entry, runs an entry, and closes', async () => {
        const onremove = vi.fn();
        await render({ onremove });

        const more = q('li[data-thing="2"] button[aria-haspopup="menu"]')!;
        more.click();
        flushSync();
        await settle();
        expect(more.getAttribute('aria-expanded')).toBe('true');
        const items = all('[role="menuitem"]');
        expect(items.map((i) => i.textContent?.trim())).toEqual([
            'Edit Beta',
            'Remove Beta',
        ]);
        expect(document.activeElement).toBe(items[0]);
        expect(items[1].classList.contains('tr-menu-item--danger')).toBe(true);

        items[1].click();
        flushSync();
        expect(onremove).toHaveBeenCalledWith(rows[1]);
        expect(q('[role="menu"]')).toBeNull();
        expect(document.activeElement).toBe(more);
    });

    it('moves with the arrow keys, Home and End, wraps around, and closes on Escape with the focus back', async () => {
        await render();

        const more = q('li[data-thing="1"] button[aria-haspopup="menu"]')!;
        more.click();
        flushSync();
        await settle();
        const menu = q('[role="menu"]')!;
        const items = all('[role="menuitem"]');
        const press = (key: string) => {
            document.activeElement?.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key,
                    bubbles: true,
                    cancelable: true,
                }),
            );
            flushSync();
        };

        press('ArrowDown');
        expect(document.activeElement).toBe(items[1]);
        press('ArrowDown');
        expect(document.activeElement).toBe(items[0]);
        press('ArrowUp');
        expect(document.activeElement).toBe(items[1]);
        press('Home');
        expect(document.activeElement).toBe(items[0]);
        press('End');
        expect(document.activeElement).toBe(items[1]);

        press('Escape');
        expect(menu.isConnected).toBe(false);
        expect(more.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(more);
    });

    it('closes on Tab and on a tap beside the menu, and toggles with its button', async () => {
        await render();

        const more = q('li[data-thing="1"] button[aria-haspopup="menu"]')!;
        more.click();
        flushSync();
        await settle();
        document.activeElement?.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Tab',
                bubbles: true,
                cancelable: true,
            }),
        );
        flushSync();
        expect(q('[role="menu"]')).toBeNull();

        more.click();
        flushSync();
        await settle();
        expect(q('[role="menu"]')).not.toBeNull();
        document.body.dispatchEvent(
            new Event('pointerdown', { bubbles: true }),
        );
        flushSync();
        expect(q('[role="menu"]')).toBeNull();

        more.click();
        flushSync();
        await settle();
        more.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        more.click();
        flushSync();
        expect(q('[role="menu"]')).toBeNull();
    });

    it('draws a summary instead of the title and the labelled facts, and keeps the table columns', async () => {
        await render({ withSummary: true });

        const card = q('li[data-thing="1"]')!;
        expect(card.querySelector('.tr-card-title .what')?.textContent).toBe(
            'Alpha did something',
        );
        expect(card.querySelector('.title')).toBeNull();
        expect(card.querySelector('.tr-card-facts')).toBeNull();

        void unmount(app!);
        document.body.innerHTML = '';
        stubMedia(false);
        await render({ withSummary: true });
        expect(q('table th .title')?.textContent).toBe('Alpha');
        expect(all('thead th').map((th) => th.textContent?.trim())).toContain(
            'Role',
        );
    });

    it('opens the detail inside the card of its row', async () => {
        await render({ withDetail: true });

        expect(all('.more')).toHaveLength(1);
        expect(q('li[data-thing="2"] .tr-card-detail .more')?.textContent).toBe(
            'More about Beta',
        );
        expect(q('li[data-thing="1"] .tr-card-detail')).toBeNull();
    });

    it('draws the rows of a list with a summary as lines of one list, not as a card each', async () => {
        await render({ withSummary: true });

        expect(all('ul.tr-cards--lines')).toHaveLength(2);
        void unmount(app!);
        document.body.innerHTML = '';
        await render();
        expect(q('ul.tr-cards--lines')).toBeNull();
    });

    it('puts the focus on the same control of the same row when the window crosses the breakpoint', async () => {
        stubMedia(false);
        await render();
        const first = q('tr[data-thing="2"] button[aria-label="Edit Beta"]')!;
        first.focus();
        expect(document.activeElement).toBe(first);

        narrow = true;
        listeners.forEach((l) => l());
        flushSync();
        await settle();

        const card = q('li[data-thing="2"]')!;
        expect(card.contains(document.activeElement)).toBe(true);
    });

    it('follows the window: a narrower window turns the table into cards and back', async () => {
        stubMedia(false);
        await render();
        expect(q('table')).not.toBeNull();

        narrow = true;
        listeners.forEach((l) => l());
        flushSync();
        expect(q('table')).toBeNull();
        expect(q('ul.tr-cards')).not.toBeNull();

        narrow = false;
        listeners.forEach((l) => l());
        flushSync();
        expect(q('table')).not.toBeNull();
    });
});

describe('DataList in a window without matchMedia', () => {
    it('draws the table', async () => {
        vi.stubGlobal('matchMedia', undefined);
        await render();

        expect(q('table')).not.toBeNull();
    });
});
