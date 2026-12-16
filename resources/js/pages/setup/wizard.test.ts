// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { ConnectionRow } from '@/lib/connections';
import type { StepName, StepRow, StepState } from '@/lib/setup';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/first-run' },
    router: { get: vi.fn(), post: vi.fn(), reload: vi.fn(), delete: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const connections = vi.hoisted(() => ({ test: vi.fn() }));
vi.mock('@/lib/connections', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    testConnection: connections.test,
}));

const plexApi = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock('@/lib/app-api', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    appRequest: plexApi.request,
}));

const { default: Wizard } = await import('./Wizard.svelte');

const ORDER: StepName[] = [
    'second_factor',
    'mail',
    'plex',
    'satellite',
    'media_share',
    'syncthing',
    'grants',
    'first_invite',
];

const LINES: Record<string, string> = {
    'setup.wizard_title': 'Setup',
    'setup.close': 'Close',
    'setup.later': 'Continue later',
    'setup.back': 'Back',
    'setup.next': 'Next',
    'setup.finish': 'To the start page',
    'setup.skip': 'Skip',
    'setup.list': 'Steps',
    'setup.step_of': 'Step :n of :total',
    'setup.required': 'Required',
    'setup.optional': 'Optional',
    'setup.state.done': 'Done',
    'setup.state.open': 'Open',
    'setup.state.skipped': 'Skipped',
    'setup.state.not_applicable': 'Not needed',
    'setup.needs': 'No permission',
    'setup.connection.open': 'Open connection',
    'setup.connection.edit': 'Open the connection page',
    'setup.complete.title': 'All set',
    'setup.complete.body': 'Optional steps are left.',
    'setup.nothing.title': 'Nothing left',
    'setup.nothing.body': 'Done or skipped.',
    'setup.dismissed_note': 'The card is hidden.',
    'setup.show_card': 'Show the card again',
    'setup.card.progress': ':done of :total steps done',
    'connections.test_title': 'Connection test',
    'connections.test': 'Test connection',
    'connections.testing': 'Testing …',
    'connections.state.ok': 'OK',
    'connections.state.unreachable': 'Unreachable',
    'connections.state.unchecked': 'Not tested yet',
    'connections.error.unreachable': 'Not reachable.',
    'connections.error.timeout': 'Timed out.',
    'connections.version': 'Version :version',
};
for (const step of ORDER) {
    LINES[`setup.step.${step}.title`] = `Title of ${step}`;
    LINES[`setup.step.${step}.lead`] = `Lead of ${step}`;
    LINES[`setup.step.${step}.action`] = `Do ${step}`;
}

const connection = (over: Partial<ConnectionRow> = {}): ConnectionRow => ({
    slug: 'plex-main',
    name: 'Plex main',
    kind: 'plex',
    state: 'unchecked',
    version: null,
    latency_ms: null,
    error_class: null,
    reauth_required: false,
    checked_at: null,
    via_satellite: null,
    ...over,
});

function steps(
    states: Partial<Record<StepName, StepState>> = {},
    over: Partial<Record<StepName, Partial<StepRow>>> = {},
): StepRow[] {
    return ORDER.map((step) => ({
        step,
        state:
            states[step] ?? (step === 'satellite' ? 'not_applicable' : 'open'),
        required: step !== 'mail' && step !== 'plex',
        href: `/page/${step}`,
        allowed: true,
        needs: [],
        connection: null,
        ...over[step],
    }));
}

let app: ReturnType<typeof mount> | undefined;

async function render(props: Record<string, unknown> = {}) {
    inertia.page.props = { translations: LINES, errors: {} };
    app = mount(Wizard as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            steps: steps(),
            current: 'plex',
            progress: { done: 2, total: 7 },
            complete: false,
            dismissed: false,
            ...props,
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

const button = (name: string) =>
    [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === name,
    ) as HTMLButtonElement | undefined;
const link = (name: string) =>
    [...document.querySelectorAll('a')].find(
        (a) => a.textContent?.trim() === name,
    ) as HTMLAnchorElement | undefined;
// Inertia writes the address with the origin; what counts is the path and the query.
const hrefOf = (a: HTMLAnchorElement | undefined) =>
    a ? new URL(a.href).pathname + new URL(a.href).search : undefined;
const text = () => document.body.textContent ?? '';

describe('the wizard: where it is', () => {
    it('says "Step 3 of 7" and fills the bar, counting only the steps that apply', async () => {
        await render();

        expect(text()).toContain('Step 3 of 7');
        expect(text()).toContain('2 of 7 steps done');
        expect(
            (document.querySelector('.tr-progress-bar') as HTMLElement).style
                .width,
        ).toBe('29%');
    });

    it('lists the steps that apply and marks the current one', async () => {
        await render();

        const items = [...document.querySelectorAll('.tr-wizard-list li a')];
        expect(items).toHaveLength(7);
        expect(items.map((a) => a.getAttribute('aria-current'))).toEqual([
            null,
            null,
            'step',
            null,
            null,
            null,
            null,
        ]);
        expect(hrefOf(items[2] as HTMLAnchorElement)).toBe(
            '/first-run?step=plex',
        );
    });

    it('lists the satellite once it applies', async () => {
        await render({
            steps: steps({ satellite: 'open' }),
            current: 'satellite',
        });

        expect(document.querySelectorAll('.tr-wizard-list li')).toHaveLength(8);
        expect(text()).toContain('Step 4 of 8');
    });

    it('names each state with a word and a shape, never a colour alone', async () => {
        await render({
            steps: steps({ second_factor: 'done', mail: 'skipped' }),
        });

        const marks = [
            ...document.querySelectorAll('.tr-wizard-list .tr-state'),
        ];
        expect(marks.slice(0, 3).map((m) => m.textContent?.trim())).toEqual([
            'Done',
            'Skipped',
            'Open',
        ]);
        expect(marks.every((m) => m.querySelector('svg') !== null)).toBe(true);
        expect(marks.map((m) => m.className)).toEqual(
            expect.arrayContaining([
                'tr-state tr-state--ok',
                'tr-state tr-state--warn',
                'tr-state tr-state--none',
            ]),
        );
    });
});

describe('the wizard: one step', () => {
    it('shows the title, the lead and whether it is required', async () => {
        await render({ current: 'media_share' });

        expect(document.querySelector('h2')?.textContent).toBe(
            'Title of media_share',
        );
        expect(text()).toContain('Lead of media_share');
        expect(document.querySelector('.tr-tag')?.textContent).toBe('Required');
    });

    it('sends the action to the page of the step, with the way back', async () => {
        await render({ current: 'media_share' });

        const open = link('Do media_share');
        expect(hrefOf(open)).toBe('/page/media_share?return=%2Ffirst-run');
        expect(open?.className).toContain('tr-button--primary');
    });

    it('says optional for an optional step', async () => {
        await render();

        expect(document.querySelector('.tr-tag')?.textContent).toBe('Optional');
    });

    it('does not offer a step the account may not do, and says why', async () => {
        await render({
            current: 'media_share',
            steps: steps({}, { media_share: { allowed: false } }),
        });

        expect(text()).toContain('No permission');
        expect(link('Do media_share')).toBeUndefined();
        expect(document.querySelector('[role="note"]')).not.toBeNull();
    });

    it('leaves the step list out of the way of a step that does not apply', async () => {
        await render({
            steps: steps(),
            current: null,
            complete: true,
            progress: { done: 7, total: 7 },
        });

        expect(document.querySelector('h2')?.textContent).toBe('All set');
    });

    it('says everything is handled when nothing is left, optional steps included', async () => {
        await render({ current: null, complete: false });

        expect(document.querySelector('h2')?.textContent).toBe('Nothing left');
    });
});

describe('the wizard: skipping and moving on', () => {
    it('skips an optional step that is open', async () => {
        await render();

        button('Skip')?.click();
        button('Skip')?.click();

        expect(inertia.router.post).toHaveBeenCalledTimes(1);
        expect(inertia.router.post.mock.calls[0][0]).toBe(
            '/first-run/steps/plex/skip',
        );
    });

    it.each([
        ['a required step', { current: 'media_share' }],
        ['a step that is done', { steps: steps({ plex: 'done' }) }],
        [
            'a step the account may not do',
            { steps: steps({}, { plex: { allowed: false } }) },
        ],
    ])('does not offer to skip %s', async (_name, props) => {
        await render(props);

        expect(button('Skip')).toBeUndefined();
    });

    it('goes back and forward over the steps that apply', async () => {
        await render({ current: 'media_share' });

        button('Back')?.click();
        expect(inertia.router.get.mock.calls[0].slice(0, 2)).toEqual([
            '/first-run',
            { step: 'plex' },
        ]);
        // Finished: the next click is possible again.
        (
            inertia.router.get.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        button('Next')?.click();
        expect(inertia.router.get.mock.calls[1].slice(0, 2)).toEqual([
            '/first-run',
            { step: 'syncthing' },
        ]);
    });

    it('cannot go back from the first step, nor forward from the last', async () => {
        await render({ current: 'second_factor' });
        expect(button('Back')?.disabled).toBe(true);
        void unmount(app!);
        document.body.innerHTML = '';

        await render({ current: 'first_invite' });
        expect(button('Next')).toBeUndefined();
        expect(hrefOf(link('To the start page'))).toBe('/dashboard');
    });

    it('lets the person leave at any time', async () => {
        await render();

        expect(hrefOf(link('Continue later'))).toBe('/dashboard');
        expect(hrefOf(link('Close'))).toBe('/dashboard');
    });

    it('makes "Next" the main button once the step is done, and the action the main button while it is open', async () => {
        await render({ current: 'media_share' });
        expect(button('Next')?.className).not.toContain('tr-button--primary');

        void unmount(app!);
        document.body.innerHTML = '';
        await render({
            current: 'media_share',
            steps: steps({ media_share: 'done' }),
        });
        expect(button('Next')?.className).toContain('tr-button--primary');
        expect(link('Do media_share')?.className).not.toContain(
            'tr-button--primary',
        );
    });
});

describe('the wizard: a connection', () => {
    const withConnection = (c: ConnectionRow) =>
        steps(
            {},
            { plex: { connection: c, href: `/admin/connections/${c.slug}` } },
        );

    it('embeds the test of the connection of the step', async () => {
        await render({ steps: withConnection(connection()) });

        expect(text()).toContain('Connection test');
        expect(text()).toContain('Plex main');
        expect(text()).toContain('Not tested yet');
        expect(button('Test connection')).toBeDefined();
        expect(hrefOf(link('Open the connection page'))).toBe(
            '/admin/connections/plex-main?return=%2Ffirst-run',
        );
        // The test is the main button: nothing is connected yet.
        expect(button('Test connection')?.className).toContain(
            'tr-button--primary',
        );
    });

    it('shows the answer of a test and reads the checklist again, staying on the step', async () => {
        connections.test.mockResolvedValue({
            state: 'ok',
            version: '1.43',
            latency_ms: 12,
            error_class: null,
            reauth_required: false,
            checked_at: null,
        });
        await render({ steps: withConnection(connection()) });

        button('Test connection')?.click();
        await vi.waitFor(() =>
            expect(text()).toContain('Version 1.43 · 12 ms'),
        );

        expect(connections.test).toHaveBeenCalledWith('plex-main');
        expect(inertia.router.reload).toHaveBeenCalledWith({
            only: ['steps', 'progress', 'complete'],
        });
        expect(text()).toContain('OK');
    });

    it('names a failed test by its class, not by what the service said', async () => {
        connections.test.mockResolvedValue({
            state: 'unreachable',
            version: null,
            latency_ms: null,
            error_class: 'timeout',
            reauth_required: false,
            checked_at: null,
        });
        await render({ steps: withConnection(connection()) });

        button('Test connection')?.click();
        await vi.waitFor(() => expect(text()).toContain('Timed out.'));
    });

    it('says so when the test got no answer at all, and reads nothing again', async () => {
        connections.test.mockResolvedValue(null);
        await render({ steps: withConnection(connection()) });

        button('Test connection')?.click();
        await vi.waitFor(() => expect(text()).toContain('Not reachable.'));
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });

    it('holds a very long name inside the page', async () => {
        const name = 'Plex '.concat('a'.repeat(120), ' ', 'ä'.repeat(60));
        await render({ steps: withConnection(connection({ name })) });

        expect(text()).toContain(name);
        expect(
            document.querySelector('.tr-wizard-test .tr-break')?.textContent,
        ).toBe(name);
    });

    it('offers no test to an account that may not manage connections, and no connection', async () => {
        await render({
            steps: steps({}, { plex: { allowed: false, connection: null } }),
        });

        expect(button('Test connection')).toBeUndefined();
        expect(document.querySelector('.tr-wizard-test')).toBeNull();
    });

    it('offers the form for a new connection when there is none', async () => {
        await render({
            steps: steps({}, { plex: { href: '/admin/connections/new/plex' } }),
        });

        expect(hrefOf(link('Do plex'))).toBe(
            '/admin/connections/new/plex?return=%2Ffirst-run',
        );
    });
});

describe('the wizard: nothing done, everything done', () => {
    it('shows no step as done when none is', async () => {
        await render({
            current: 'second_factor',
            progress: { done: 0, total: 7 },
        });

        expect(text()).toContain('Step 1 of 7');
        expect(
            document.querySelectorAll('.tr-wizard-list .tr-state--ok'),
        ).toHaveLength(0);
        expect(
            (document.querySelector('.tr-progress-bar') as HTMLElement).style
                .width,
        ).toBe('0%');
    });

    it('shows every step as done when all are', async () => {
        const all = Object.fromEntries(
            ORDER.filter((s) => s !== 'satellite').map((s) => [s, 'done']),
        ) as Record<StepName, StepState>;
        await render({
            steps: steps(all),
            current: null,
            complete: true,
            progress: { done: 7, total: 7 },
        });

        expect(
            document.querySelectorAll('.tr-wizard-list .tr-state--ok'),
        ).toHaveLength(7);
        expect(
            (document.querySelector('.tr-progress-bar') as HTMLElement).style
                .width,
        ).toBe('100%');
        expect(button('Skip')).toBeUndefined();
        expect(link('To the start page')?.className).toContain(
            'tr-button--primary',
        );
    });
});

describe('the wizard: the hidden card', () => {
    it('says the card is hidden and shows it again on request', async () => {
        await render({ dismissed: true });

        expect(text()).toContain('The card is hidden.');
        button('Show the card again')?.click();
        expect(inertia.router.delete).toHaveBeenCalledWith('/first-run/card', {
            preserveScroll: true,
        });
    });

    it('says nothing about it while it is shown', async () => {
        await render();

        expect(text()).not.toContain('The card is hidden.');
    });
});

describe('the wizard: the media share step', () => {
    it('embeds the proposals when a plex connection is ok and the manual link otherwise', async () => {
        plexApi.request.mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({
                connection: { slug: 'plex-main', name: 'Plex main' },
                error: null,
                libraries: [],
                prefixes: [],
            }),
        });

        await render({
            current: 'media_share',
            plex_connections: [{ id: 1, slug: 'plex-main', name: 'Plex main' }],
        });
        await vi.waitFor(() =>
            expect(document.querySelector('.tr-plexprop')).not.toBeNull(),
        );
        expect(plexApi.request).toHaveBeenCalledWith(
            '/api/v1/app/media-shares/plex/plex-main',
            'GET',
        );
        expect(link('Do media_share')).toBeDefined();

        void unmount(app!);
        app = undefined;
        document.body.innerHTML = '';
        plexApi.request.mockClear();
        await render({ current: 'media_share', plex_connections: [] });
        expect(document.querySelector('.tr-plexprop')).toBeNull();
        expect(plexApi.request).not.toHaveBeenCalled();
        expect(link('Do media_share')).toBeDefined();
    });
});
