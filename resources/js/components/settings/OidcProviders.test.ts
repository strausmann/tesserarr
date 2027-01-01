// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { OidcProviderRow } from '@/lib/oidc-providers';

const inertia = vi.hoisted(() => ({
    page: {
        props: { translations: {}, errors: {} } as Record<string, unknown>,
        url: '/',
    },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
const toasted = vi.hoisted(() => vi.fn());
vi.mock('svelte-sonner', () => ({ toast: { error: toasted } }));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: OidcProviders } = await import('./OidcProviders.svelte');
const { listed } = await import('./oidc-providers.test-support.svelte');
// The errors of the page are reactive, as they are in the app.
Object.defineProperty(inertia.page.props, 'errors', {
    get: () => listed.errors,
    set: (errors: Record<string, unknown>) => {
        listed.errors = errors;
    },
});

const home: OidcProviderRow = {
    id: 7,
    slug: 'home',
    display_name: 'Home',
    issuer: 'https://auth.example.org/application/o/tesserarr/',
    client_id: 'tesserarr',
    has_secret: true,
    scopes: 'openid email profile',
    enabled: true,
    mfa_trust: 'require_own',
    max_age: 300,
    sort_order: 0,
    auto_link_by_verified_email: false,
    logo: null,
    users: 4,
    version: 'state-1',
    callback_url: 'https://tesserarr.example.org/auth/oidc/home/callback',
};

let app: ReturnType<typeof mount> | undefined;

async function render(providers: OidcProviderRow[]): Promise<void> {
    listed.providers = providers;
    app = mount(OidcProviders as Component<Record<string, unknown>>, {
        target: document.body,
        props: {
            get providers() {
                return listed.providers;
            },
        },
    });
    flushSync();
    await tick();
}

function input(label: string): HTMLInputElement {
    const node = [...document.querySelectorAll('label')].find((l) =>
        l.textContent?.trim().startsWith(label),
    );
    const id = node?.getAttribute('for');

    return (
        id ? document.getElementById(id) : node?.querySelector('input')
    ) as HTMLInputElement;
}

function type(field: HTMLInputElement, value: string): void {
    field.value = value;
    field.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

function buttonNamed(name: string): HTMLButtonElement {
    return [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === name,
    ) as HTMLButtonElement;
}

beforeEach(() => {
    document.body.innerHTML = '';
    toasted.mockClear();
    inertia.router.put.mockClear();
    inertia.router.post.mockClear();
    inertia.router.delete.mockClear();
    inertia.page.props.errors = {};
    confirmation.ensureConfirmed.mockReset();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('OIDC providers of the sign-in settings', () => {
    it('adds a provider with a slug made from its name and the safe defaults', async () => {
        await render([]);
        expect(document.body.textContent).toContain('oidc.empty');
        expect(document.body.textContent).toContain('oidc.edit.new');

        type(input('oidc.field.display_name'), 'Heim Anmeldung');
        type(input('oidc.field.issuer'), 'https://auth.example.org/');
        type(input('oidc.field.client_id'), 'tesserarr');
        type(input('oidc.field.client_secret'), 'synthetic');
        buttonNamed('oidc.save').form!.requestSubmit();
        await tick();
        // A new provider needs a fresh second factor first.
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'oidc_provider',
            'confirmation.action.oidc_provider',
        );

        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/sign-in/oidc',
            expect.objectContaining({
                slug: 'heim-anmeldung',
                display_name: 'Heim Anmeldung',
                client_secret: 'synthetic',
                mfa_trust: 'require_own',
                auto_link_by_verified_email: false,
                max_age: 300,
            }),
            expect.anything(),
        );
    });

    it('edits a provider without sending its secret, and shows the redirect address', async () => {
        await render([home]);
        expect(document.body.textContent).toContain(
            'auth.example.org/…/tesserarr/',
        );
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();

        expect(document.body.textContent).toContain('oidc.edit.title');
        expect(document.body.textContent).toContain(home.callback_url);
        type(input('oidc.field.display_name'), 'Renamed');
        buttonNamed('oidc.save').form!.requestSubmit();
        await tick();
        // A new name is no security setting: no confirmation.
        expect(confirmation.ensureConfirmed).not.toHaveBeenCalled();

        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7',
            expect.objectContaining({
                display_name: 'Renamed',
                slug: 'home',
                client_secret: '',
            }),
            expect.anything(),
        );
    });

    it('saves the switch and the trust of a provider at once', async () => {
        await render([home]);
        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"]',
        )!;
        toggle.click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledOnce(),
        );
        expect(inertia.router.put.mock.calls[0][1]).toMatchObject({
            enabled: false,
            mfa_trust: 'require_own',
            client_secret: '',
        });

        expect(inertia.router.put.mock.calls[0][2]).toMatchObject({
            errorBag: 'oidc',
        });

        await finish(0, 'onSuccess');

        document
            .querySelector<HTMLInputElement>('input[value="trust_if_proven"]')!
            .click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledTimes(2),
        );
        expect(inertia.router.put.mock.calls[1][1]).toMatchObject({
            mfa_trust: 'trust_if_proven',
            enabled: true,
        });
    });

    it('warns when auto-link is switched on', async () => {
        await render([]);
        const warning = document.getElementById('oidc-autolink-warning')!;
        expect(warning.getAttribute('role')).toBeNull();
        input('oidc.field.auto_link').click();
        flushSync();
        expect(warning.getAttribute('role')).toBe('alert');
        expect(warning.textContent).toBe('oidc.field.auto_link_warning');
    });

    it('asks before removing a provider and then removes it', async () => {
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        expect(document.body.textContent).toContain('oidc.danger.body_users');
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();

        const confirm = [...document.querySelectorAll('button')]
            .filter((b) => b.textContent?.trim() === 'oidc.remove')
            .pop()!;
        confirm.click();
        // Removing needs a fresh second factor first (task review M6).
        await vi.waitFor(() =>
            expect(inertia.router.delete).toHaveBeenCalledWith(
                '/settings/sign-in/oidc/7',
                expect.anything(),
            ),
        );
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'oidc_provider',
            'confirmation.action.oidc_provider',
        );
        (
            inertia.router.delete.mock.calls[0][1] as {
                onSuccess: () => void;
                onFinish: () => void;
            }
        ).onSuccess();
        (
            inertia.router.delete.mock.calls[0][1] as { onFinish: () => void }
        ).onFinish();
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        await tick();
        expect(document.body.textContent).toContain('oidc.edit.new');
    });

    it('removes nothing when the second factor is not confirmed', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();
        [...document.querySelectorAll('button')]
            .filter((b) => b.textContent?.trim() === 'oidc.remove')
            .pop()!
            .click();
        await vi.waitFor(() =>
            expect(confirmation.ensureConfirmed).toHaveBeenCalledOnce(),
        );
        await tick();
        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('uploads a logo for a saved provider and removes it again', async () => {
        await render([{ ...home, logo: '/auth/oidc/logos/' + 'a'.repeat(64) }]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();

        const shown =
            document.querySelector<HTMLImageElement>('img.tr-oidc-logo')!;
        expect(shown.getAttribute('src')).toBe(
            '/auth/oidc/logos/' + 'a'.repeat(64),
        );
        const field =
            document.querySelector<HTMLInputElement>('input[type="file"]')!;
        expect(field.accept).toBe('image/png,image/jpeg,image/webp');

        const file = new File(
            [new Uint8Array([0x89, 0x50, 0x4e, 0x47])],
            'logo.png',
            { type: 'image/png' },
        );
        Object.defineProperty(field, 'files', { value: [file] });
        field.dispatchEvent(new Event('change', { bubbles: true }));
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7/logo',
            { logo: file },
            expect.objectContaining({ forceFormData: true }),
        );

        (
            inertia.router.post.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        await new Promise((r) => setTimeout(r, 0));
        await tick();
        buttonNamed('oidc.logo.remove').click();
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/settings/sign-in/oidc/7/logo',
            expect.anything(),
        );
    });

    it('asks to save a new provider before its logo', async () => {
        await render([]);
        expect(document.querySelector('input[type="file"]')).toBeNull();
        expect(document.body.textContent).toContain('oidc.logo.after_save');
    });

    it('shows the errors of the server under their fields', async () => {
        inertia.page.props.errors = { oidc: { issuer: 'not https' } };
        await render([]);
        expect(document.body.textContent).toContain('not https');
    });

    it('keeps the dialog open and shows the refusal when accounts would be left without a way in (ADR-0025)', async () => {
        inertia.page.props.errors = {
            oidc: {
                provider:
                    'Accounts that would be left without a way to sign in: 3.',
            },
        };
        await render([home]);
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
        buttonNamed('oidc.remove').click();
        flushSync();
        await tick();

        expect(
            document.querySelector('#oidc-provider-error')?.textContent,
        ).toContain('left without a way to sign in: 3');
        expect(
            document
                .querySelector('#oidc-provider-error')
                ?.getAttribute('role'),
        ).toBe('alert');
    });

    it('shows the refusal of a switch-off under the list and sets the switch back', async () => {
        inertia.page.props.errors = {
            oidc: {
                enabled:
                    'Accounts that would be left without a way to sign in: 1.',
            },
        };
        await render([home]);
        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"]',
        )!;
        toggle.click();
        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(toggle.checked).toBe(false);

        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        await new Promise((r) => setTimeout(r, 0));
        await tick();

        expect(toggle.checked).toBe(true);
        expect(
            document.querySelector('#oidc-enabled-error')?.textContent,
        ).toContain('without a way to sign in: 1');
        // The refusal describes the switch that was used, not the provider open in the form below.
        expect(toggle.getAttribute('aria-describedby')).toBe(
            'oidc-enabled-error',
        );
    });

    const finish = async (nth: number, result: 'onSuccess' | 'onError') => {
        const options = inertia.router.put.mock.calls[nth][2] as Partial<
            Record<'onSuccess' | 'onError' | 'onFinish', (e?: unknown) => void>
        >;
        options[result]?.(
            result === 'onError'
                ? ((inertia.page.props.errors as { oidc?: unknown }).oidc ?? {})
                : { flash: { oidc_version: listed.providers[0]?.version } },
        );
        options.onFinish?.();
        flushSync();
        await new Promise((r) => setTimeout(r, 0));
        await tick();
    };
    const switchOf = () =>
        document.querySelector<HTMLInputElement>('input[role="switch"]')!;
    const trustOf = (value: string) =>
        document.querySelector<HTMLInputElement>(`input[value="${value}"]`)!;
    const sent = (nth: number) =>
        inertia.router.put.mock.calls[nth][1] as Record<string, unknown>;
    const pickHome = async () => {
        (document.getElementById('oidc-7') as HTMLAnchorElement).click();
        flushSync();
        await tick();
    };
    const saveForm = async () => {
        const before = inertia.router.put.mock.calls.length;
        buttonNamed('oidc.save').form!.requestSubmit();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledTimes(before + 1),
        );
    };

    it('shows the state the server holds after a refused change, not the one that was tried', async () => {
        await render([home]);
        trustOf('trust').click();
        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        // Another operator switched the provider off: the answer brings that state.
        listed.providers = [{ ...home, enabled: false, version: 'state-2' }];
        flushSync();
        await finish(0, 'onError');

        expect(trustOf('require_own').checked).toBe(true);
        expect(trustOf('trust').checked).toBe(false);
        expect(switchOf().checked).toBe(false);
    });

    it('shows the stored state again when the request failed without an answer', async () => {
        await render([home]);
        switchOf().click();
        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        await new Promise((r) => setTimeout(r, 0));
        await tick();

        expect(switchOf().checked).toBe(true);
    });

    it('sends the state it showed with a switch, and with the form the state the form was filled from', async () => {
        await render([home]);
        await pickHome();
        listed.providers = [
            { ...home, display_name: 'Theirs', version: 'state-2' },
        ];
        flushSync();

        switchOf().click();
        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(sent(0).version).toBe('state-2');
        // The form was behind already: the own switch does not make it current.
        listed.providers = [{ ...home, enabled: false, version: 'state-3' }];
        flushSync();
        await finish(0, 'onSuccess');
        await saveForm();
        expect(sent(1).version).toBe('state-1');
    });

    it('follows its own changes: a second save and a save after the own switch name the new state', async () => {
        await render([home]);
        await pickHome();
        await saveForm();
        listed.providers = [{ ...home, version: 'state-2' }];
        flushSync();
        await finish(0, 'onSuccess');
        await saveForm();
        expect(sent(1).version).toBe('state-2');
        await finish(1, 'onSuccess');

        switchOf().click();
        await vi.waitFor(() =>
            expect(inertia.router.put).toHaveBeenCalledTimes(3),
        );
        listed.providers = [{ ...home, enabled: false, version: 'state-3' }];
        flushSync();
        await finish(2, 'onSuccess');
        await saveForm();
        // The open form no longer switches the provider on again.
        expect(sent(3)).toMatchObject({ version: 'state-3', enabled: false });
    });

    it('shows the refusal of the form next to its save button', async () => {
        inertia.page.props.errors = { oidc: { enabled: 'changed meanwhile' } };
        await render([home]);
        await pickHome();
        await saveForm();
        listed.providers = [{ ...home, version: 'state-2' }];
        flushSync();
        await finish(0, 'onError');

        const shown = document.querySelectorAll('#oidc-enabled-error');
        expect(shown).toHaveLength(1);
        expect(shown[0].closest('form')).not.toBeNull();
    });

    it.each(['switch', 'form save'])(
        'leaves a form that was filled again while the %s was running alone',
        async (action) => {
            const office = {
                ...home,
                id: 8,
                slug: 'office',
                display_name: 'Office',
                version: 'office-1',
            };
            await render([home, office]);
            await pickHome();
            if (action === 'switch') {
                switchOf().click();
                await vi.waitFor(() =>
                    expect(inertia.router.put).toHaveBeenCalled(),
                );
            } else {
                await saveForm();
            }
            (document.getElementById('oidc-8') as HTMLAnchorElement).click();
            flushSync();
            await tick();
            input('oidc.field.enabled').click();
            flushSync();
            // The answer brings a newer state of both, the second changed by somebody else.
            listed.providers = [
                { ...home, enabled: false, version: 'state-2' },
                { ...office, version: 'office-2' },
            ];
            flushSync();
            await finish(0, 'onSuccess');
            await saveForm();

            expect(sent(1)).toMatchObject({
                version: 'office-1',
                enabled: false,
            });
        },
    );

    const puts = (n: number) =>
        vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalledTimes(n));
    const settle = async () => {
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        await tick();
    };
    const answer = async (nth: number, row: Partial<OidcProviderRow>) => {
        listed.providers = [{ ...home, ...row }];
        flushSync();
        await finish(nth, 'onSuccess');
    };

    const locked = (control: Element) =>
        control.getAttribute('aria-disabled') === 'true';
    const controls = () => [
        ...document.querySelectorAll<HTMLInputElement>(
            'input[role="switch"], input[type="radio"], input[type="file"]',
        ),
        buttonNamed('oidc.save'),
        buttonNamed('oidc.remove'),
    ];

    it('locks every changing control while a change is on its way, and nothing else', async () => {
        await render([home, { ...home, id: 8, display_name: 'Office' }]);
        await pickHome();
        switchOf().click();
        await settle();

        expect(controls().map(locked)).not.toContain(false);
        // Never `disabled`: a locked control keeps the focus.
        expect(controls().map((c) => c.disabled)).not.toContain(true);
        expect(document.querySelector('[aria-busy="true"]')).not.toBeNull();
        expect(input('oidc.field.display_name').disabled).toBe(false);
        expect(buttonNamed('oidc.add').disabled).toBe(false);
    });

    it('ignores a second click on the switch until the answer, and works normally after it', async () => {
        await render([home]);
        switchOf().click();
        await puts(1);
        switchOf().click();
        await settle();
        expect(inertia.router.put).toHaveBeenCalledTimes(1);

        await answer(0, { enabled: false, version: 'state-2' });
        expect(switchOf().checked).toBe(false);
        expect(locked(switchOf())).toBe(false);
        switchOf().click();
        await puts(2);
        expect(sent(1)).toMatchObject({ enabled: true, version: 'state-2' });
        expect(toasted).not.toHaveBeenCalled();
    });

    it.each(['switch', 'save'])(
        'keeps what was typed and names the new state after an own %s',
        async (how) => {
            await render([home]);
            await pickHome();
            type(input('oidc.field.scopes'), 'openid profile');
            if (how === 'switch') {
                switchOf().click();
                await puts(1);
            } else {
                await saveForm();
            }
            type(input('oidc.field.display_name'), 'Typed meanwhile');
            await answer(0, {
                enabled: how === 'save',
                scopes: how === 'save' ? 'openid profile' : home.scopes,
                version: 'state-2',
            });
            await saveForm();

            expect(sent(1)).toMatchObject({
                version: 'state-2',
                display_name: 'Typed meanwhile',
                scopes: 'openid profile',
                enabled: how === 'save',
            });
        },
    );

    // onFinish alone is what Inertia calls after a network error, a server error and a dropped visit.
    it.each(['onError', 'no answer'])(
        'unlocks after a change that was not saved (%s)',
        async (how) => {
            await render([home]);
            await pickHome();
            switchOf().click();
            await puts(1);
            if (how === 'onError') {
                await finish(0, 'onError');
            } else {
                (
                    inertia.router.put.mock.calls[0][2] as {
                        onFinish: () => void;
                    }
                ).onFinish();
            }
            await settle();

            expect(controls().map(locked)).not.toContain(true);
            expect(switchOf().checked).toBe(true);
            expect(document.querySelector('[aria-busy="true"]')).toBeNull();
        },
    );

    it('shows a refused removal in the dialog', async () => {
        await render([home]);
        await pickHome();
        buttonNamed('oidc.remove').click();
        flushSync();
        const inDialog = () =>
            [...document.querySelectorAll('[role="dialog"] button')].find((b) =>
                b.textContent?.includes('oidc.remove'),
            ) as HTMLButtonElement;
        inDialog().click();
        await vi.waitFor(() =>
            expect(inertia.router.delete).toHaveBeenCalled(),
        );
        flushSync();
        expect(locked(inDialog())).toBe(true);
        const options = inertia.router.delete.mock.calls[0][1] as {
            onError: (e: Record<string, string>) => void;
            onFinish: () => void;
        };
        inertia.page.props.errors = { oidc: { confirmation: 'confirm first' } };
        options.onError({ confirmation: 'confirm first' });
        options.onFinish();
        await settle();

        expect(
            document.querySelector('[role="dialog"] [role="alert"]')
                ?.textContent,
        ).toContain('confirm first');
        expect(locked(inDialog())).toBe(false);
        expect(toasted).not.toHaveBeenCalled();
    });

    const office = {
        ...home,
        id: 8,
        slug: 'office',
        display_name: 'Office',
        version: 'office-1',
    };
    const pickOffice = async () => {
        (document.getElementById('oidc-8') as HTMLAnchorElement).click();
        flushSync();
        await tick();
    };
    const scopesError = () => document.body.textContent?.includes('bad scopes');

    it('reports a refusal that arrives for another provider by name, not at its fields', async () => {
        await render([home, office]);
        await pickHome();
        await saveForm();
        await pickOffice();
        inertia.page.props.errors = { oidc: { scopes: 'bad scopes' } };
        await finish(0, 'onError');

        expect(scopesError()).toBe(false);
        expect(toasted).toHaveBeenCalledExactlyOnceWith('oidc.refused_for');
    });

    it('takes a refusal away when another provider is picked', async () => {
        await render([home, office]);
        await pickHome();
        await saveForm();
        inertia.page.props.errors = { oidc: { scopes: 'bad scopes' } };
        await finish(0, 'onError');
        await pickOffice();

        expect(scopesError()).toBe(false);
        expect(toasted).not.toHaveBeenCalled();
    });

    it('brings the same provider, picked again while its save was running, to the saved state', async () => {
        await render([home, office]);
        await pickHome();
        type(input('oidc.field.display_name'), 'Renamed');
        await saveForm();
        await pickOffice();
        await pickHome();
        listed.providers = [
            { ...home, display_name: 'Renamed', version: 'state-2' },
            office,
        ];
        flushSync();
        await finish(0, 'onSuccess');
        await saveForm();

        // Saving it does not take the change back, and is not refused as somebody else's.
        expect(sent(1)).toMatchObject({
            display_name: 'Renamed',
            version: 'state-2',
        });
    });

    it('locks from the look-up of the confirmation on, and saves once', async () => {
        let confirm = (_done: boolean): void => {};
        confirmation.ensureConfirmed.mockImplementationOnce(
            () => new Promise<boolean>((resolve) => (confirm = resolve)),
        );
        await render([home]);
        await pickHome();
        type(input('oidc.field.client_id'), 'other-client');
        buttonNamed('oidc.save').focus();
        buttonNamed('oidc.save').click();
        await settle();

        expect(controls().map(locked)).not.toContain(false);
        const note = () =>
            document.querySelector('.tr-waiting-note')?.textContent?.trim();
        expect(note()).toBe('');
        // The dialog returns the focus to the button, which has to take it.
        expect(buttonNamed('oidc.save').disabled).toBe(false);
        buttonNamed('oidc.save').click();
        switchOf().click();
        confirm(true);
        await settle();
        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(switchOf().checked).toBe(true);
        expect(note()).toBe('oidc.saving');
    });

    it('unlocks when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValueOnce(false);
        await render([home]);
        await pickHome();
        type(input('oidc.field.client_id'), 'other-client');
        buttonNamed('oidc.save').click();
        await settle();

        expect(inertia.router.put).not.toHaveBeenCalled();
        expect(controls().map(locked)).not.toContain(true);
    });

    it.each([
        ['takes the listed state when it shows what was sent', {}, 'state-2'],
        [
            'keeps its old state when the list shows something else',
            { display_name: 'Theirs' },
            'state-1',
        ],
    ])(
        'without a flashed state (taken by another tab) %s',
        async (_, theirs, next) => {
            await render([home]);
            await pickHome();
            type(input('oidc.field.scopes'), '  ');
            type(input('oidc.field.display_name'), 'Renamed ');
            await saveForm();
            listed.providers = [
                {
                    ...home,
                    display_name: 'Renamed',
                    version: 'state-2',
                    ...theirs,
                },
            ];
            flushSync();
            const options = inertia.router.put.mock.calls[0][2] as {
                onSuccess: (page: unknown) => void;
                onFinish: () => void;
            };
            options.onSuccess({ flash: {} });
            options.onFinish();
            await settle();
            await saveForm();

            expect(sent(1).version).toBe(next);
        },
    );

    it.each([
        ['a field set back to what it was', 'openid email profile'],
        ['a field typed on', 'openid email'],
    ])('keeps %s while its save was running', async (_, later) => {
        await render([home]);
        await pickHome();
        type(input('oidc.field.scopes'), 'openid profile');
        await saveForm();
        type(input('oidc.field.scopes'), later);
        await answer(0, { scopes: 'openid profile', version: 'state-2' });

        expect(input('oidc.field.scopes').value).toBe(later);
    });

    it('sends what was submitted when the form is filled anew while the confirmation is looked up', async () => {
        let confirm = (_done: boolean): void => {};
        confirmation.ensureConfirmed.mockImplementationOnce(
            () => new Promise<boolean>((resolve) => (confirm = resolve)),
        );
        await render([home]);
        await pickHome();
        type(input('oidc.field.client_id'), 'other-client');
        buttonNamed('oidc.save').form!.requestSubmit();
        await settle();
        buttonNamed('oidc.add').click();
        flushSync();
        confirm(true);
        await settle();

        expect(sent(0)).toMatchObject({
            display_name: 'Home',
            client_id: 'other-client',
            version: 'state-1',
        });
    });

    it('follows the state its change left, not a later one the page shows', async () => {
        await render([home]);
        await pickHome();
        switchOf().click();
        await puts(1);
        // Somebody else wrote after this change, before the page was read again.
        listed.providers = [{ ...home, enabled: false, version: 'state-3' }];
        flushSync();
        const options = inertia.router.put.mock.calls[0][2] as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };
        options.onSuccess({ flash: { oidc_version: 'state-2' } });
        options.onFinish();
        await settle();
        await saveForm();

        expect(sent(1).version).toBe('state-2');
    });

    it('shows a missing confirmation at the form', async () => {
        await render([home]);
        await pickHome();
        await saveForm();
        inertia.page.props.errors = { oidc: { confirmation: 'confirm first' } };
        await finish(0, 'onError');

        expect(
            document.querySelector('#oidc-enabled-error')?.textContent?.trim(),
        ).toBe('confirm first');
    });
});
