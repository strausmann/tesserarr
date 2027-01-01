// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { HeaderSettings } from '@/lib/header';

const inertia = vi.hoisted(() => ({
    page: { props: { translations: {} } as Record<string, unknown>, url: '/' },
    router: { put: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async (..._args: unknown[]) => true),
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: HeaderSettingsPanel } =
    await import('./HeaderSettings.svelte');

const off: HeaderSettings = {
    enabled: false,
    mfa_trust: 'require_own',
    options: ['require_own', 'trust'],
    configured: true,
    portal: 'Pangolin',
    subject_header: 'Remote-User-Id',
    name_header: 'Remote-Name',
    email_header: null,
    secret_header: 'X-Tesserarr-Header-Auth',
    proxies: ['192.0.2.0/24', '192.0.2.7'],
    stable: true,
};

let app: ReturnType<typeof mount> | undefined;

async function render(header: HeaderSettings): Promise<void> {
    app = mount(HeaderSettingsPanel as Component<Record<string, unknown>>, {
        target: document.body,
        props: { header },
    });
    flushSync();
    await tick();
}

const save = () =>
    document.querySelector<HTMLButtonElement>('button[type="submit"]')!;
const radios = () => [
    ...document.querySelectorAll<HTMLInputElement>('input[type="radio"]'),
];
const switchBox = () =>
    document.querySelector<HTMLInputElement>('input[type="checkbox"]')!;

async function submit(): Promise<void> {
    save().form!.requestSubmit();
    await tick();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.put.mockClear();
    confirmation.ensureConfirmed.mockClear();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('Header settings', () => {
    it('shows what the environment says, and the secret only as set', async () => {
        await render(off);
        const text = document.body.textContent ?? '';

        expect(
            document.querySelector('[data-test="header-portal"]')?.textContent,
        ).toBe('Pangolin');
        expect(text).toContain('Remote-User-Id');
        expect(text).toContain('Remote-Name');
        expect(text).toContain('192.0.2.0/24, 192.0.2.7');
        expect(text).toContain('X-Tesserarr-Header-Auth');
        expect(
            document.querySelector('[data-test="header-secret"]')?.textContent,
        ).toBe('header.config.secret_set');
        // No address header configured: said so.
        expect(text).toContain('header.config.none');
        expect(
            document.querySelector('[data-test="header-unstable"]'),
        ).toBeNull();
    });

    it('warns when the subject header is no immutable identifier', async () => {
        await render({ ...off, stable: false });

        expect(
            document.querySelector('[data-test="header-unstable"]')
                ?.textContent,
        ).toBe('header.unstable');
    });

    it('cannot be switched on while no secret is set, and says why', async () => {
        await render({ ...off, configured: false, proxies: [] });

        expect(switchBox().disabled).toBe(true);
        expect(
            document.querySelector('[data-test="header-secret"]')?.textContent,
        ).toBe('header.config.secret_missing');
        expect(document.body.textContent).toContain('header.config.none');
    });

    it('can still be switched off when the secret has gone', async () => {
        await render({ ...off, enabled: true, configured: false });

        expect(switchBox().disabled).toBe(false);
    });

    it('offers the two trust settings a header has, and nothing to save until something changed', async () => {
        await render(off);

        expect(radios().map((r) => r.value)).toEqual(['require_own', 'trust']);
        expect(radios()[0].checked).toBe(true);
        expect(save().getAttribute('aria-disabled')).toBe('true');
    });

    it('asks for a fresh second factor before it switches the method on', async () => {
        await render(off);
        switchBox().click();
        flushSync();
        await submit();

        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'header_sign_in',
            'confirmation.action.header_sign_in',
        );
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in/header',
            { enabled: true, mfa_trust: 'require_own' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('sends nothing when the confirmation is cancelled', async () => {
        confirmation.ensureConfirmed.mockResolvedValue(false);
        await render(off);
        radios()[1].click();
        flushSync();
        await submit();

        expect(inertia.router.put).not.toHaveBeenCalled();
    });

    it('switches the method off without asking', async () => {
        await render({ ...off, enabled: true });
        switchBox().click();
        flushSync();
        await submit();

        expect(confirmation.ensureConfirmed).not.toHaveBeenCalled();
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in/header',
            { enabled: false, mfa_trust: 'require_own' },
            expect.anything(),
        );
    });

    it('unblocks the save button when the request finished', async () => {
        await render({ ...off, enabled: true });
        radios()[1].click();
        flushSync();
        await submit();
        expect(save().getAttribute('aria-disabled')).toBe('true');

        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();
        // Without an answer the stored state shows again, and the next choice can be saved.
        expect(radios()[0].checked).toBe(true);
        radios()[1].click();
        flushSync();
        expect(save().getAttribute('aria-disabled')).toBe('false');
    });

    it('keeps a refusal of another panel off its own switch', async () => {
        inertia.page.props.errors = {
            enabled: 'x',
            oidc: { enabled: 'theirs' },
        };
        await render(off);

        expect(document.body.textContent).not.toContain('theirs');
        expect(document.querySelector('[id$="-enabled-error"]')).toBeNull();
    });

    it('shows the refusal next to the switch and puts the switch back (ADR-0025)', async () => {
        inertia.page.props.errors = {
            header: {
                enabled:
                    'Accounts that would be left without a way to sign in: 2.',
            },
        };
        await render({ ...off, enabled: true });
        switchBox().click();
        radios()[1].click();
        flushSync();
        await submit();
        expect(switchBox().checked).toBe(false);

        (
            inertia.router.put.mock.calls[0][2] as { onFinish: () => void }
        ).onFinish();
        flushSync();

        expect(switchBox().checked).toBe(true);
        // The trust tried along with it is taken back too.
        expect(radios()[0].checked).toBe(true);
        expect(radios()[1].checked).toBe(false);
        expect(
            document.querySelector('#header-enabled-error')?.textContent,
        ).toContain('left without a way to sign in: 2');
        delete inertia.page.props.errors;
    });

    it('shows the stored state again after a cancelled confirmation', async () => {
        confirmation.ensureConfirmed.mockImplementationOnce(() =>
            Promise.resolve(false),
        );
        await render({ ...off, enabled: true });
        radios()[1].click();
        flushSync();
        await submit();

        expect(inertia.router.put).not.toHaveBeenCalled();
        expect(radios()[0].checked).toBe(true);
    });

    it('says that the confirmation is missing', async () => {
        inertia.page.props.errors = {
            header: { confirmation: 'confirm first' },
        };
        await render(off);

        expect(
            document
                .querySelector('#header-enabled-error')
                ?.textContent?.trim(),
        ).toBe('confirm first');
        delete inertia.page.props.errors;
    });

    it('locks the switch and the choice from the look-up on, and keeps them focusable', async () => {
        let confirm = (_done: boolean): void => {};
        confirmation.ensureConfirmed.mockImplementationOnce(
            () => new Promise<boolean>((resolve) => (confirm = resolve)),
        );
        await render({ ...off, enabled: true });
        radios()[1].click();
        flushSync();
        await submit();
        const toggle = switchBox();

        radios()[0].click();
        toggle.click();
        flushSync();
        expect(radios()[1].checked).toBe(true);
        expect(toggle.checked).toBe(true);
        for (const control of [toggle, ...radios(), save()]) {
            expect(control.getAttribute('aria-disabled')).toBe('true');
            expect(control.disabled).toBe(false);
        }

        confirm(true);
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/sign-in/header',
            { enabled: true, mfa_trust: expect.any(String) },
            expect.anything(),
        );
    });

    it.each([
        ['a cancelled confirmation', false],
        ['a save', true],
    ])('keeps the focus on the save button after %s', async (_, confirmed) => {
        confirmation.ensureConfirmed.mockResolvedValueOnce(confirmed);
        await render({ ...off, enabled: true });
        radios()[1].click();
        flushSync();
        save().focus();
        save().click();
        await new Promise((r) => setTimeout(r, 0));
        const options = inertia.router.put.mock.calls[0]?.[2] as
            | { onFinish: () => void }
            | undefined;
        options?.onFinish();
        flushSync();

        expect(radios()[0].checked).toBe(true);
        // jsdom keeps the focus on a button that gets disabled, a browser does not.
        expect(save().disabled).toBe(false);
        expect(save().getAttribute('aria-disabled')).toBe('true');
        expect(document.activeElement).toBe(save());
        save().click();
        await new Promise((r) => setTimeout(r, 0));
        expect(inertia.router.put).toHaveBeenCalledTimes(confirmed ? 1 : 0);
    });

    it('says that it is saving only once the request is on its way', async () => {
        let confirm = (_done: boolean): void => {};
        confirmation.ensureConfirmed.mockImplementationOnce(
            () => new Promise<boolean>((resolve) => (confirm = resolve)),
        );
        await render({ ...off, enabled: true });
        radios()[1].click();
        flushSync();
        await submit();
        const note = () =>
            document.querySelector('p[role="status"]')?.textContent?.trim();
        expect(note()).toBe('');

        confirm(true);
        await new Promise((r) => setTimeout(r, 0));
        flushSync();
        expect(note()).toBe('oidc.saving');
    });
});
