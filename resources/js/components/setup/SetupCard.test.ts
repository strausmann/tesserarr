// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CardData } from '@/lib/setup';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/dashboard' },
    router: { put: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: SetupCard } = await import('./SetupCard.svelte');

const LINES: Record<string, string> = {
    'setup.card.title': 'Setup',
    'setup.card.progress': ':done of :total steps done',
    'setup.card.next': 'Next: :step',
    'setup.card.continue': 'Continue setup',
    'setup.card.dismiss': 'Hide setup',
    'setup.step.plex.title': 'Connect Plex',
    'setup.step.media_share.title': 'Create a media share',
};

let app: ReturnType<typeof mount> | undefined;

async function render(card: Partial<CardData> = {}) {
    inertia.page.props = { translations: LINES, errors: {} };
    app = mount(SetupCard, {
        target: document.body,
        props: {
            card: {
                done: 3,
                total: 7,
                next: 'plex',
                href: '/first-run',
                ...card,
            },
        },
    });
    flushSync();
    await tick();
}

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

const bar = () => document.querySelector('[role="progressbar"]') as HTMLElement;

describe('the setup card of the start page', () => {
    it('shows the progress, as words and as a bar', async () => {
        await render();

        expect(document.body.textContent).toContain('3 of 7 steps done');
        expect(bar().getAttribute('aria-label')).toBe('Setup');
        expect(bar().getAttribute('aria-valuenow')).toBe('3');
        expect(bar().getAttribute('aria-valuemax')).toBe('7');
        expect(bar().getAttribute('aria-valuetext')).toBe('3 of 7 steps done');
        expect((bar().firstElementChild as HTMLElement).style.width).toBe(
            '43%',
        );
    });

    it('names the next step and leads to the wizard', async () => {
        await render();

        expect(document.body.textContent).toContain('Next: Connect Plex');
        const link = document.querySelector('a') as HTMLAnchorElement;
        expect(link.textContent?.trim()).toBe('Continue setup');
        expect(new URL(link.href).pathname).toBe('/first-run');
    });

    it('names a different next step when the server does', async () => {
        await render({ next: 'media_share', done: 4 });

        expect(document.body.textContent).toContain(
            'Next: Create a media share',
        );
        expect(document.body.textContent).toContain('4 of 7 steps done');
    });

    it('says no next step when there is none to name', async () => {
        await render({ next: null });

        expect(document.body.textContent).not.toContain('Next:');
    });

    it('keeps an empty bar for a list where nothing applies', async () => {
        await render({ done: 0, total: 0, next: null });

        expect((bar().firstElementChild as HTMLElement).style.width).toBe('0%');
    });

    it('hides the card on request, once', async () => {
        await render();
        const hide = [...document.querySelectorAll('button')].find((b) =>
            b.textContent?.includes('Hide setup'),
        ) as HTMLButtonElement;

        hide.click();
        hide.click();
        flushSync();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][0]).toBe('/first-run/card');
        expect(hide.disabled).toBe(true);

        // The request ends: the button may be used again.
        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        expect(hide.disabled).toBe(false);
    });
});
