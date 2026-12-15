// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { SvelteMap } from 'svelte/reactivity';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/connections' },
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), reload: vi.fn() },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

vi.mock('@/lib/confirmation.svelte', () => ({
    ensureConfirmed: vi.fn(async () => false),
}));

const plexLink = vi.hoisted(() => ({
    start: vi.fn(),
    poll: vi.fn(),
    draft: vi.fn(),
    stored: vi.fn(),
}));

vi.mock('@/lib/connections', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    startPlexLink: plexLink.start,
    pollPlexLink: plexLink.poll,
    testDraft: plexLink.draft,
    testConnection: plexLink.stored,
}));

const { default: Connections } = await import('./Connections.svelte');
const { default: ConnectionEdit } = await import('./ConnectionEdit.svelte');

let app: ReturnType<typeof mount> | undefined;

async function render(
    component: Component<any>,
    props: Record<string, unknown>,
) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(component, { target: document.body, props });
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

const row = (over: Record<string, unknown> = {}) => ({
    slug: 'sonarr-hd',
    name: 'Sonarr HD',
    kind: 'sonarr',
    state: 'ok',
    version: '4.0.1',
    latency_ms: 20,
    error_class: null,
    reauth_required: false,
    checked_at: null,
    via_satellite: null,
    ...over,
});

const detail = (over: Record<string, unknown> = {}) => ({
    ...row(),
    base_url: 'http://sonarr.example.invalid:8989',
    has_key: true,
    key_set_at: '2026-12-01T10:00:00Z',
    via_satellite_id: null,
    ...over,
});

const groups = (items: Record<string, unknown>[]) =>
    ['plex', 'sonarr', 'radarr', 'prowlarr', 'syncthing'].map((kind) => ({
        kind,
        items: items.filter((i) => i.kind === kind),
    }));

describe('the overview', () => {
    it('shows a card per kind and a row per instance, with no default instance', async () => {
        await render(Connections, {
            groups: groups([
                row(),
                row({ slug: 'sonarr-4k', name: 'Sonarr 4K' }),
            ]),
            can_manage: true,
        });

        expect(document.querySelectorAll('.tr-kind-card')).toHaveLength(5);
        expect(document.querySelectorAll('.tr-kind-row')).toHaveLength(2);
        expect(document.body.textContent).toContain('Sonarr 4K');
        expect(
            document.querySelector('a[href$="/admin/connections/sonarr-hd"]'),
        ).not.toBeNull();
        expect(document.querySelectorAll('.tr-kind-add')).toHaveLength(5);
    });

    it('offers no add link to somebody who may only look', async () => {
        await render(Connections, {
            groups: groups([row()]),
            can_manage: false,
        });

        expect(document.querySelectorAll('.tr-kind-add')).toHaveLength(0);
    });

    it('says why a connection failed, and asks for a new Plex sign-in', async () => {
        await render(Connections, {
            groups: groups([
                row({
                    kind: 'plex',
                    slug: 'plex-a',
                    name: 'Plex A',
                    state: 'unauthorized',
                    error_class: 'reauth_required',
                    reauth_required: true,
                }),
            ]),
            can_manage: true,
        });

        expect(document.body.textContent).toContain('connections.reauth');
        expect(document.body.textContent).toContain(
            'connections.error.reauth_required',
        );
    });
});

describe('the detail page', () => {
    // Hints and field names belong to the kind of the connection (a Plex page once spoke of Sonarr).
    it.each(['plex', 'sonarr', 'radarr', 'prowlarr', 'syncthing'])(
        'shows the hints of the kind %s and no other',
        async (kind) => {
            await render(ConnectionEdit, {
                connection: null,
                kind,
                satellites: [],
                can_manage: true,
            });

            const text = document.body.textContent ?? '';
            expect(text).toContain(`connections.address_hint.${kind}`);
            expect(text).toContain(`connections.slug_hint.${kind}`);
            for (const other of [
                'plex',
                'sonarr',
                'radarr',
                'prowlarr',
                'syncthing',
            ].filter((k) => k !== kind)) {
                expect(text).not.toContain(`connections.address_hint.${other}`);
                expect(text).not.toContain(`connections.slug_hint.${other}`);
            }
            const url =
                document.querySelector<HTMLInputElement>('input[type="url"]')!;
            expect(url.placeholder).toContain(kind);
        },
    );

    it('calls the Plex key a token, says the sign-in made it, and offers sign-in again and a manual replace', async () => {
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'plex',
                slug: 'plex-a',
                base_url: 'https://plex.example.invalid:32400',
                has_key: true,
            }),
            kind: 'plex',
            satellites: [],
            can_manage: true,
        });

        const text = document.body.textContent ?? '';
        expect(text).toContain('connections.key_plex');
        expect(text).toContain('connections.plex.signed_in');
        expect(text).toContain('connections.plex.sign_in_again');
        expect(text).toContain('connections.plex.manual');
        // No API key wording, no second sign-in button in the test area, no field before "by hand".
        expect(text).not.toContain('connections.key_replace');
        expect(text).not.toContain('connections.key_set');
        expect(
            [...document.querySelectorAll('button')].filter((b) =>
                b.textContent?.includes('connections.plex.sign_in'),
            ).length,
        ).toBe(1);
        expect(document.querySelector('input[type="password"]')).toBeNull();

        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.includes('connections.plex.manual'))!
            .click();
        flushSync();
        expect(document.querySelector('input[type="password"]')).not.toBeNull();
    });

    it('keeps API key for Sonarr, Radarr, Prowlarr and Syncthing', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        expect(document.body.textContent).toContain('connections.key_replace');
        expect(document.body.textContent).not.toContain('connections.plex.');
    });

    it('stops with the reason when the test of the values failed, and saves anyway on request', async () => {
        inertia.page.props = {
            translations: {},
            errors: { connection_test: 'refused' },
        };
        app = mount(ConnectionEdit as Component<any>, {
            target: document.body,
            props: {
                connection: detail(),
                kind: 'sonarr',
                satellites: [],
                can_manage: true,
            },
        });
        await tick();

        expect(document.body.textContent).toContain('connections.save_blocked');
        expect(document.body.textContent).toContain(
            'connections.error.refused',
        );
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.includes('connections.save_anyway'))!
            .click();
        await tick();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            save_anyway: true,
        });
    });

    it('keeps the typed key after a save that came back with an error, so that "save anyway" sends it', async () => {
        inertia.page.props = {
            translations: {},
            errors: { connection_test: 'refused' },
        };
        app = mount(ConnectionEdit as Component<any>, {
            target: document.body,
            props: {
                connection: null,
                kind: 'radarr',
                satellites: [],
                can_manage: true,
            },
        });
        await tick();
        const set = (selector: string, value: string) => {
            const input = document.querySelector<HTMLInputElement>(selector)!;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        set('input[type="text"]', 'Radarr HD');
        set('input[type="url"]', 'http://radarr.example.invalid:7878');
        set('input[type="password"]', 'fixture-not-a-secret');
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();

        // The server stopped the save: the request finishes without success.
        inertia.router.post.mock.calls[0][2].onFinish();
        flushSync();
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.includes('connections.save_anyway'))!
            .click();
        await tick();

        expect(inertia.router.post.mock.calls[1][1]).toMatchObject({
            api_key: 'fixture-not-a-secret',
            save_anyway: true,
        });
    });

    it('does not offer "save anyway" before a test failed, and never sends the flag with a normal save', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        expect(document.body.textContent).not.toContain(
            'connections.save_anyway',
        );
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();

        expect(inertia.router.put.mock.calls[0][1]).not.toHaveProperty(
            'save_anyway',
        );
    });

    it('tests the typed values of an unsaved form with the draft test, key included only when typed', async () => {
        plexLink.draft.mockResolvedValue({
            state: 'ok',
            version: '4.0.1',
            latency_ms: 12,
            error_class: null,
            reauth_required: false,
            checked_at: null,
        });
        await render(ConnectionEdit, {
            connection: null,
            kind: 'radarr',
            satellites: [],
            can_manage: true,
        });
        const set = (selector: string, value: string) => {
            const input = document.querySelector<HTMLInputElement>(selector)!;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        set('input[type="url"]', 'http://radarr.example.invalid:7878');
        set('input[type="password"]', 'fixture-not-a-secret');
        flushSync();

        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.includes('connections.test'))!
            .click();
        await tick();
        await tick();

        expect(plexLink.draft).toHaveBeenCalledWith({
            kind: 'radarr',
            slug: null,
            base_url: 'http://radarr.example.invalid:7878',
            api_key: 'fixture-not-a-secret',
            via_satellite_id: null,
        });
        expect(plexLink.stored).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('connections.version');
    });

    it('tests the stored connection when the form is untouched, and the typed values once it is not', async () => {
        const answer = {
            state: 'ok',
            version: '4.0.1',
            latency_ms: 12,
            error_class: null,
            reauth_required: false,
            checked_at: null,
        };
        plexLink.stored.mockResolvedValue(answer);
        plexLink.draft.mockResolvedValue(answer);
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });
        const press = async () => {
            [...document.querySelectorAll('button')]
                .find((b) => b.textContent?.trim() === 'connections.test')!
                .click();
            await tick();
            await tick();
        };

        await press();
        expect(plexLink.stored).toHaveBeenCalledWith('sonarr-hd');
        expect(plexLink.draft).not.toHaveBeenCalled();

        const address =
            document.querySelector<HTMLInputElement>('input[type="url"]')!;
        address.value = 'http://sonarr.example.invalid:9999';
        address.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        await press();

        expect(plexLink.draft).toHaveBeenCalledWith(
            expect.objectContaining({
                slug: 'sonarr-hd',
                base_url: 'http://sonarr.example.invalid:9999',
                api_key: null,
            }),
        );
    });

    it('never shows a stored key, only that there is one', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(document.body.textContent).toContain('connections.key_set');
    });

    it('asks for the key again when the address changes origin', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        const address =
            document.querySelector<HTMLInputElement>('input[type="url"]')!;
        address.value = 'http://other.example.invalid:8989';
        address.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();

        expect(document.body.textContent).toContain(
            'connections.key_new_address',
        );
    });

    it('sends a new connection with its kind and the key', async () => {
        await render(ConnectionEdit, {
            connection: null,
            kind: 'radarr',
            satellites: [],
            can_manage: true,
        });

        const set = (selector: string, value: string) => {
            const input = document.querySelector<HTMLInputElement>(selector)!;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        set('input[type="text"]', 'Radarr HD');
        set('input[type="url"]', 'http://radarr.example.invalid:7878');
        set('input[type="password"]', 'fixture-not-a-secret');
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();

        const [url, body] = inertia.router.post.mock.calls[0];
        expect(url).toBe('/admin/connections');
        expect(body).toMatchObject({
            kind: 'radarr',
            name: 'Radarr HD',
            slug: 'radarr-hd',
            api_key: 'fixture-not-a-secret',
            via_satellite_id: null,
        });
    });

    it('lets a Plex token be pasted, next to the sign-in button', async () => {
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'plex',
                slug: 'plex-a',
                base_url: 'https://plex.example.invalid:32400',
                has_key: false,
            }),
            kind: 'plex',
            satellites: [],
            can_manage: true,
        });

        const token = document.querySelector<HTMLInputElement>(
            'input[type="password"]',
        )!;
        expect(token).not.toBeNull();
        expect(document.body.textContent).toContain('connections.plex.sign_in');
        token.value = 'fixture-not-a-secret';
        token.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();

        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            api_key: 'fixture-not-a-secret',
        });
    });

    it('can change the address of a Plex connection: it says the token is dropped and asks for a fresh confirmation', async () => {
        const { ensureConfirmed } = await import('@/lib/confirmation.svelte');
        vi.mocked(ensureConfirmed).mockResolvedValueOnce(true);
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'plex',
                slug: 'plex-a',
                base_url: 'https://plex.example.invalid:32400',
            }),
            kind: 'plex',
            satellites: [],
            can_manage: true,
        });

        const address =
            document.querySelector<HTMLInputElement>('input[type="url"]')!;
        address.value = 'https://other.example.invalid:32400';
        address.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        expect(document.body.textContent).toContain(
            'connections.plex.address_drops_token',
        );

        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();
        await tick();

        expect(ensureConfirmed).toHaveBeenCalledWith(
            'connection_address',
            expect.any(String),
        );
        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            base_url: 'https://other.example.invalid:32400',
            api_key: null,
        });
    });

    it('does not save an address change of a connection with a stored key without the confirmation', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        const address =
            document.querySelector<HTMLInputElement>('input[type="url"]')!;
        address.value = 'http://other.example.invalid:8989';
        address.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();

        expect(inertia.router.put).not.toHaveBeenCalled();
    });

    it('keeps what was typed when the save comes back with the same stored connection (a validation error)', async () => {
        const box = new SvelteMap<string, any>([['c', detail()]]);
        inertia.page.props = { translations: {}, errors: {} };
        app = mount(ConnectionEdit, {
            target: document.body,
            props: {
                get connection() {
                    return box.get('c');
                },
                kind: 'sonarr',
                satellites: [],
                can_manage: true,
            },
        });
        await tick();
        const name =
            document.querySelector<HTMLInputElement>('input[type="text"]')!;
        name.value = 'Typed meanwhile';
        name.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();

        // The redirect after a failed validation: the same stored values, as a new object.
        box.set('c', { ...detail() });
        flushSync();
        expect(
            document.querySelector<HTMLInputElement>('input[type="text"]')!
                .value,
        ).toBe('Typed meanwhile');

        // A saved change hands over different stored values: the form follows them.
        box.set('c', detail({ name: 'Saved name' }));
        flushSync();
        expect(
            document.querySelector<HTMLInputElement>('input[type="text"]')!
                .value,
        ).toBe('Saved name');
    });

    it('keeps the execution selector for a connection whose satellite is revoked, so it can move back to central', async () => {
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'syncthing',
                slug: 'st-a',
                base_url: 'http://127.0.0.1:8384',
                has_key: false,
                via_satellite_id: 7,
            }),
            kind: 'syncthing',
            satellites: [],
            can_manage: true,
        });

        expect(document.body.textContent).toContain('connections.run_at');
        expect(document.body.textContent).toContain('connections.run_revoked');
        expect(document.body.textContent).toContain('connections.run_central');
    });

    it('disables the Plex sign-in for an http address and says why, while pasting stays possible', async () => {
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'plex',
                slug: 'plex-a',
                base_url: 'http://plex.example.invalid:32400',
                has_key: false,
            }),
            kind: 'plex',
            satellites: [],
            can_manage: true,
        });

        const button = [...document.querySelectorAll('button')].find((b) =>
            b.textContent?.includes('connections.plex.sign_in'),
        )!;
        expect(button.disabled).toBe(true);
        expect(document.body.textContent).toContain(
            'connections.plex.https_required',
        );
        expect(document.querySelector('input[type="password"]')).not.toBeNull();
    });

    describe('Plex sign-in refusals', () => {
        const signInAndPoll = async (poll: unknown) => {
            vi.useFakeTimers();
            vi.spyOn(window, 'open').mockReturnValue(null);
            plexLink.start.mockResolvedValue({
                pin_id: 7,
                auth_url: 'https://app.plex.tv/auth',
                expires_in: 900,
            });
            plexLink.poll.mockResolvedValue(poll);
            await render(ConnectionEdit, {
                connection: detail({
                    kind: 'plex',
                    slug: 'plex-a',
                    base_url: 'https://plex.example.invalid:32400',
                    has_key: false,
                }),
                kind: 'plex',
                satellites: [],
                can_manage: true,
            });
            [...document.querySelectorAll('button')]
                .find((b) =>
                    b.textContent?.includes('connections.plex.sign_in'),
                )!
                .click();
            await vi.advanceTimersByTimeAsync(2100);
            flushSync();
            vi.useRealTimers();
        };

        afterEach(() => {
            vi.useRealTimers();
            vi.restoreAllMocks();
        });

        it('says a shared server is not accepted, and only that', async () => {
            await signInAndPoll('not_owned');

            expect(document.body.textContent).toContain(
                'connections.plex.not_owned',
            );
            expect(document.body.textContent).not.toContain(
                'connections.plex.wrong_server',
            );
        });

        it('says an address plex.tv does not list for the server is not accepted, and only that', async () => {
            await signInAndPoll('wrong_server');

            expect(document.body.textContent).toContain(
                'connections.plex.wrong_server',
            );
            expect(document.body.textContent).not.toContain(
                'connections.plex.not_owned',
            );
        });

        it('shows neither refusal for a plain failure', async () => {
            await signInAndPoll('failed');

            expect(document.body.textContent).toContain(
                'connections.plex.failed',
            );
            expect(document.body.textContent).not.toContain(
                'connections.plex.not_owned',
            );
            expect(document.body.textContent).not.toContain(
                'connections.plex.wrong_server',
            );
        });
    });

    it('offers no change to somebody who may only look', async () => {
        await render(ConnectionEdit, {
            connection: detail(),
            kind: 'sonarr',
            satellites: [],
            can_manage: false,
        });

        expect(document.querySelector('button[type="submit"]')).toBeNull();
        expect(document.body.textContent).not.toContain('connections.remove');
    });

    it('asks for a fresh confirmation before a connection goes through a satellite, and does not save without it', async () => {
        const { ensureConfirmed } = await import('@/lib/confirmation.svelte');
        await render(ConnectionEdit, {
            connection: detail({
                kind: 'syncthing',
                slug: 'st',
                via_satellite_id: null,
                has_key: false,
            }),
            kind: 'syncthing',
            satellites: [{ id: 3, name: 'Cellar' }],
            can_manage: true,
        });

        document
            .querySelector<HTMLButtonElement>(
                '[role="radio"]:not([aria-checked="true"])',
            )!
            .click();
        flushSync();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();

        expect(ensureConfirmed).toHaveBeenCalledWith(
            'satellite_connection',
            expect.any(String),
        );
        expect(inertia.router.put).not.toHaveBeenCalled();
    });
});

describe('the external address (task 22c)', () => {
    it('shows an open icon beside a row that has an address and none beside one that has not', async () => {
        await render(Connections, {
            groups: groups([
                row({ open_url: 'https://sonarr.example.org/' }),
                row({ slug: 'sonarr-4k', name: 'Sonarr 4K', open_url: null }),
            ]),
            can_manage: true,
        });

        const links = document.querySelectorAll('a.tr-open');
        expect(links).toHaveLength(1);
        expect(links[0].getAttribute('href')).toBe(
            'https://sonarr.example.org/',
        );
        expect(links[0].getAttribute('target')).toBe('_blank');
    });

    it('sends the typed address, and null when the field is emptied', async () => {
        await render(ConnectionEdit, {
            connection: detail({
                external_url: 'https://sonarr.example.org/',
                open_url: 'https://sonarr.example.org/',
            }),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });
        const field = [
            ...document.querySelectorAll<HTMLInputElement>('input'),
        ].find((input) => input.value === 'https://sonarr.example.org/')!;
        field.value = '';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await tick();
        document
            .querySelector<HTMLFormElement>('#tr-connection-form')!
            .requestSubmit();
        await tick();
        await tick();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            external_url: null,
        });
    });

    it('draws the open link of a stored connection, and the hint without an address', async () => {
        await render(ConnectionEdit, {
            connection: detail({ external_url: null, open_url: null }),
            kind: 'sonarr',
            satellites: [],
            can_manage: true,
        });

        expect(document.querySelector('a.tr-open-text')).toBeNull();
        expect(document.body.textContent).toContain('connections.open.none');
    });
});
