// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { toast } from 'svelte-sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: { props: {}, url: '/login' },
}));

import AuthLayout from './AuthLayout.svelte';
import FocusLayout from './FocusLayout.svelte';

// A toast needs a Toaster on the page, or nobody sees it: the rate limit (lib/throttled.ts) is told by one. The
// pages without the app frame (sign-in, second factor, invitation, first run) have the AuthLayout, the wizard the
// FocusLayout; neither may be without one.

let mounted: ReturnType<typeof mount> | null = null;

beforeEach(() => {
    // jsdom has no matchMedia; the toaster asks for the colour scheme.
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
    }));
});

afterEach(() => {
    if (mounted) {
        void unmount(mounted);
        mounted = null;
    }
    document.body.innerHTML = '';
});

async function shows(layout: Component<any>): Promise<boolean> {
    mounted = mount(layout, { target: document.body, props: { title: 'x' } });
    flushSync();
    toast.error('request.throttled.visible');
    await tick();
    await new Promise((resolve) => setTimeout(resolve, 50));

    return (
        document.body.textContent?.includes('request.throttled.visible') ??
        false
    );
}

// Which layouts the application has is read from app.ts, not listed here: a layout that is added there, with no
// toaster in it or in what it builds on, fails this test without anybody having to remember it. The text reading
// cannot tell a toaster that is switched off by a condition from one that is on; the two layouts that are mounted
// below show the behaviour (and why: a layout of the app frame needs a signed-in person's page props to mount).
const layoutSources = import.meta.glob<string>(
    '/resources/js/layouts/**/*.svelte',
    { query: '?raw', import: 'default', eager: true },
);
const components = import.meta.glob<string>(
    '/resources/js/{components,pages}/**/*.svelte',
    { query: '?raw', import: 'default', eager: true },
);
const appSource =
    Object.values(
        import.meta.glob<string>('/resources/js/app.ts', {
            query: '?raw',
            import: 'default',
            eager: true,
        }),
    )[0] ?? '';

/**
 * What the router hands out for one page, by path under /resources/js/layouts: `return Name;` is one layout, the list
 * form `return [Outer, Inner];` is a chain (the page sits in Inner, Inner in Outer). A chain needs one toaster, not one
 * in every link.
 */
function layoutsOfTheApp(): string[][] {
    const imports = new Map<string, string>();
    for (const match of appSource.matchAll(
        /import (\w+) from '@\/layouts\/([^']+\.svelte)'/g,
    )) {
        imports.set(match[1], `/resources/js/layouts/${match[2]}`);
    }
    const known = (names: string[]) =>
        names
            .map((name) => imports.get(name.trim()))
            .filter((path): path is string => path !== undefined);
    const single = [...appSource.matchAll(/return (\w+);/g)].map((match) =>
        known([match[1]]),
    );
    const chains = [...appSource.matchAll(/return \[([^\]]*)\];/g)].map(
        (match) => known(match[1].split(',')),
    );

    return [...single, ...chains].filter((group) => group.length > 0);
}

/** Every layout file the router hands out, in any form. */
function allLayoutsOfTheApp(): string[] {
    return [...new Set(layoutsOfTheApp().flat())];
}

/** A layout and the layouts it builds on, by their `@/layouts/` imports. */
function withWhatItBuildsOn(path: string, seen = new Set<string>()): string[] {
    if (seen.has(path)) {
        return [...seen];
    }
    seen.add(path);
    for (const match of (layoutSources[path] ?? '').matchAll(
        /from '@\/layouts\/([^']+\.svelte)'/g,
    )) {
        withWhatItBuildsOn(`/resources/js/layouts/${match[1]}`, seen);
    }

    return [...seen];
}

describe('every layout the app hands out', () => {
    it('is found in app.ts (the guard sees the layouts, or it guards nothing)', () => {
        // Also the one that is only handed out in the list form (the settings layout inside the app frame).
        expect(allLayoutsOfTheApp().sort()).toEqual([
            '/resources/js/layouts/AppLayout.svelte',
            '/resources/js/layouts/AuthLayout.svelte',
            '/resources/js/layouts/FocusLayout.svelte',
            '/resources/js/layouts/settings/Layout.svelte',
        ]);
    });

    it('has a toaster in it or in what it builds on', () => {
        // A page gets a chain of layouts: one toaster in the chain, or in what a link builds on, is enough.
        const without = layoutsOfTheApp().filter(
            (chain) =>
                !chain
                    .flatMap((path) => withWhatItBuildsOn(path))
                    .some((part) =>
                        /<Toaster\s*\/>/.test(layoutSources[part] ?? ''),
                    ),
        );

        expect(without).toEqual([]);
    });
});

// The same for refusals (lib/refusals.ts): what no page shows itself goes to the shared place, which therefore has
// to be in every layout and in every dialog, and the router has to be watched. A JSON answer does not pass the router:
// a component that takes the errors of one hands them over itself.
describe('the place for refusals', () => {
    it('is in every layout the app hands out, or in what it builds on', () => {
        const without = layoutsOfTheApp().filter(
            (chain) =>
                !chain
                    .flatMap((path) => withWhatItBuildsOn(path))
                    .some((part) =>
                        /<Refusals\s*\/>/.test(layoutSources[part] ?? ''),
                    ),
        );

        expect(without).toEqual([]);
    });

    it('is told of every visit (app.ts)', () => {
        expect(appSource).toContain('watchRefusals(router)');
        expect(appSource).toContain('watchDoubleSends(router)');
    });

    it('is in the one dialog of the interface', () => {
        const modal = Object.entries(components)
            .filter(([, source]) => source.includes('aria-modal'))
            .map(([path]) => path);

        expect(modal).toEqual(['/resources/js/components/ui/Dialog.svelte']);
        expect(components[modal[0]!]).toContain('<Refusals scope={id} />');
    });

    // A JSON answer passes no router. Every place that sends one is listed here with the number of its calls, so that
    // taking one away is red; the two code dialogs are also tested by what they do.
    it('is called at every place that shows the refusal of a JSON answer', () => {
        const calls = Object.fromEntries(
            Object.entries(components)
                .map(
                    ([path, source]) =>
                        [
                            path.replace('/resources/js/', ''),
                            source.split('showRefusal(').length - 1,
                        ] as const,
                )
                .filter(([, count]) => count > 0),
        );

        expect(calls).toEqual({
            'components/account/ConfirmDialog.svelte': 1,
            'components/account/TotpSetup.svelte': 1,
            'components/invitations/FirstFactorStep.svelte': 1,
            'components/invitations/Invitations.svelte': 1,
            'components/tokens/TokenForm.svelte': 1,
            'pages/admin/Satellites.svelte': 2,
        });
    });

    // What it sees: the errors, message or reason read off a value that was awaited, whatever the value is called,
    // or taken apart on the spot. What it cannot: one handed on to another function or component first.
    it('is not forgotten by a new component that reads such a refusal', () => {
        const readsRefusal = (source: string): boolean =>
            /const \{[^}]*\b(errors|message|reason)\b[^}]*\} = await /.test(
                source,
            ) ||
            [...source.matchAll(/\b(\w+) = await /g)].some(([, name]) =>
                new RegExp(`\\b${name}\\??\\.(errors|message|reason)\\b`).test(
                    source,
                ),
            );
        expect(
            [
                'const answer = await send(); problem = answer.errors.name;',
                'const { message } = await send();',
                'reply = await send(); show(reply?.reason);',
            ].filter(readsRefusal),
        ).toHaveLength(3);
        expect(readsRefusal('const rows = await send(); rows.total;')).toBe(
            false,
        );

        // These say it in a line of their own with role="alert" or a toast.
        const ownLine = [
            '/resources/js/components/invitations/RecoveryInvitation.svelte',
            '/resources/js/components/media-shares/PlexProposals.svelte',
            '/resources/js/components/users/SecondFactors.svelte',
            '/resources/js/pages/account/Security.svelte',
        ];
        const silent = Object.entries(components)
            .filter(
                ([path, source]) =>
                    readsRefusal(source) &&
                    !source.includes('showRefusal(') &&
                    !ownLine.includes(path),
            )
            .map(([path]) => path);

        expect(silent).toEqual([]);
    });

    // A background request moves no focus and is nobody's to send: a new one is a decision, not a habit.
    it('knows every visit that runs in the background', () => {
        const background = Object.entries(components)
            .filter(([, source]) => /\basync:\s*true\b/.test(source))
            .map(([path]) => path);

        expect(background).toEqual([
            '/resources/js/pages/admin/settings/Mail.svelte',
        ]);
    });

    // The shared place knows a message by its words: a page that words a code itself must mark where it does.
    it('is told where a page words a refusal code itself', () => {
        const unmarked = Object.entries(components)
            .filter(
                ([, source]) =>
                    source.includes('.${errors.') &&
                    !source.includes('data-refusal='),
            )
            .map(([path]) => path);

        expect(unmarked).toEqual([]);
    });
});

describe('the layouts without the app frame', () => {
    it('show a toast: the sign-in pages (AuthLayout)', async () => {
        expect(await shows(AuthLayout as Component<any>)).toBe(true);
    });

    it('show a toast: the wizard (FocusLayout, the reference that always did)', async () => {
        expect(await shows(FocusLayout as Component<any>)).toBe(true);
    });
});
