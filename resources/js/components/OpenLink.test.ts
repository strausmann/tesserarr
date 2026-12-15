// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import { afterEach, describe, expect, it } from 'vitest';
import OpenLink from './OpenLink.svelte';

let app: ReturnType<typeof mount> | undefined;

function render(props: Record<string, unknown>): void {
    document.body.innerHTML = '';
    app = mount(OpenLink, { target: document.body, props: props as never });
    flushSync();
}

afterEach(() => {
    if (app) void unmount(app);
    app = undefined;
});

describe('OpenLink', () => {
    it('opens an http address in a new tab without handing over the opener or the referrer', () => {
        render({
            href: 'https://sonarr.example.org/',
            label: 'Open Sonarr (opens in a new tab)',
        });
        const a = document.querySelector('a') as HTMLAnchorElement;

        expect(a.getAttribute('href')).toBe('https://sonarr.example.org/');
        expect(a.target).toBe('_blank');
        expect(a.rel).toContain('noopener');
        expect(a.rel).toContain('noreferrer');
        expect(a.getAttribute('aria-label')).toBe(
            'Open Sonarr (opens in a new tab)',
        );
        expect(a.className).toBe('tr-open');
    });

    it('draws a text link with the visible word when a text is given', () => {
        render({
            href: 'https://app.plex.tv/desktop/',
            label: 'Open in Plex: Movies (opens in a new tab)',
            text: 'Open in Plex',
        });
        const a = document.querySelector('a') as HTMLAnchorElement;

        expect(a.className).toBe('tr-open-text');
        expect(a.textContent).toContain('Open in Plex');
    });

    it.each([
        'javascript:alert(1)',
        'data:text/html,x',
        'ftp://host/',
        '//host/path',
        '',
    ])('draws no link for %s', (href) => {
        render({ href, label: 'x', hint: 'No external address stored' });

        expect(document.querySelector('a')).toBeNull();
        expect(document.body.textContent).toContain(
            'No external address stored',
        );
    });

    it('draws nothing at all without an address and without a hint', () => {
        render({ href: null, label: 'x' });

        expect(document.querySelector('a')).toBeNull();
        expect(document.body.textContent?.trim()).toBe('');
    });
});
