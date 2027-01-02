// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clearRefusals, refusals } from '@/lib/refusals.svelte';
import Refusals from './Refusals.svelte';

let mounted: ReturnType<typeof mount>[] = [];

const render = (scope: string | null = null): HTMLElement => {
    const target = document.body.appendChild(document.createElement('div'));
    mounted.push(
        mount(Refusals as Component<Record<string, unknown>>, {
            target,
            props: { scope },
        }),
    );
    flushSync();

    return target;
};

const alerts = (target: HTMLElement): string[] =>
    [...target.querySelectorAll('[role="alert"]')].map((alert) =>
        alert.textContent!.replace(/\s+/g, ' ').trim(),
    );

beforeEach(() => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    mounted.forEach((app) => void unmount(app));
    mounted = [];
    clearRefusals();
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('the shared refusal place', () => {
    it('has no alert while there is nothing to say', () => {
        expect(alerts(render())).toEqual([]);
    });

    it('shows and announces what no part of the page shows, until dismissed', () => {
        const target = render();
        refusals.shown = ['Confirm this first.', 'Not allowed.'];
        flushSync();

        expect(alerts(target)).toEqual(['Confirm this first.Not allowed.']);
        expect(target.querySelector('[data-open]')).not.toBeNull();

        target.querySelector('button')!.click();
        flushSync();

        expect(alerts(target)).toEqual([]);
        expect(target.querySelector('[data-open]')).toBeNull();
    });

    it('only announces what the page shows itself', () => {
        const target = render();
        refusals.spoken = ['Name taken.'];
        flushSync();

        expect(alerts(target)).toEqual(['Name taken.']);
        expect(target.querySelector('[role="alert"]')!.className).toBe(
            'sr-only',
        );
        expect(target.querySelector('button')).toBeNull();
    });

    it('is the one place of its scope: the dialog, not the page behind it', () => {
        const page = render();
        const dialog = render('d');
        refusals.scope = 'd';
        refusals.shown = ['In the dialog.'];
        flushSync();

        expect(alerts(page)).toEqual([]);
        expect(alerts(dialog)).toEqual(['In the dialog.']);
    });
});
