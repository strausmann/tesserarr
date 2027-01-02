// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/account' },
    router: { delete: vi.fn() },
}));
const confirmation = vi.hoisted(() => ({
    ensureConfirmed: vi.fn(async () => true),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));
vi.mock('@/lib/confirmation.svelte', () => confirmation);

const { default: MailHeldNotice } = await import('./MailHeldNotice.svelte');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    await new Promise((r) => setTimeout(r, 0));
    await tick();
    flushSync();
};

async function render(hold: { releasable: boolean } | null): Promise<void> {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(MailHeldNotice as Component<Record<string, unknown>>, {
        target: document.body,
        props: { hold },
    });
    flushSync();
    await tick();
}

const button = (text: string) =>
    [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === text,
    );

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.delete.mockReset();
    confirmation.ensureConfirmed.mockReset();
    confirmation.ensureConfirmed.mockResolvedValue(true);
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

describe('mail held back', () => {
    it('leads to the key field', async () => {
        const field = document.createElement('textarea');
        field.id = 'pgp-key';
        await render({ releasable: true });
        document.body.append(field);

        button('account.pgp.hold.store')!.click();

        expect(document.activeElement).toBe(field);
    });

    it('goes on without a key only after a second click and a fresh confirmation', async () => {
        await render({ releasable: true });

        button('account.pgp.hold.release')!.click();
        flushSync();
        button('account.pgp.cancel')!.click();
        flushSync();
        expect(confirmation.ensureConfirmed).not.toHaveBeenCalled();

        confirmation.ensureConfirmed.mockResolvedValueOnce(false);
        button('account.pgp.hold.release')!.click();
        flushSync();
        button('account.pgp.hold.release_confirm')!.click();
        await settle();
        expect(inertia.router.delete).not.toHaveBeenCalled();

        button('account.pgp.hold.release_confirm')!.click();
        await settle();
        expect(confirmation.ensureConfirmed).toHaveBeenCalledWith(
            'pgp_key',
            'confirmation.action.pgp_hold_release',
        );
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/account/pgp-key/hold',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('keeps the focus on the question, the way back and then the answer', async () => {
        await render({ releasable: true });
        const focused = () => document.activeElement?.textContent?.trim();

        button('account.pgp.hold.release')!.click();
        await settle();
        expect(focused()).toBe('account.pgp.hold.release_confirm');
        button('account.pgp.cancel')!.click();
        await settle();
        expect(focused()).toBe('account.pgp.hold.release');

        button('account.pgp.hold.release')!.click();
        await settle();
        button('account.pgp.hold.release_confirm')!.click();
        await settle();
        await inertia.router.delete.mock.calls[0][1].onSuccess();
        await unmount(app!);
        app = undefined;
    });

    it('moves the focus to the message once the hold is gone', async () => {
        const { default: Harness } =
            await import('./MailHeldNotice.test-support.svelte');
        inertia.page.props = { translations: {}, errors: {} };
        app = mount(Harness as Component<Record<string, unknown>>, {
            target: document.body,
        });
        flushSync();

        button('account.pgp.hold.release')!.click();
        await settle();
        button('account.pgp.hold.release_confirm')!.click();
        await settle();
        const options = inertia.router.delete.mock.calls[0][1];
        // The server answers: the hold is gone from the page, then the visit succeeds.
        button('drop-hold')!.click();
        flushSync();
        await options.onSuccess();
        await settle();

        expect(document.activeElement?.getAttribute('role')).toBe('status');
        expect(document.activeElement?.textContent?.trim()).toBe(
            'account.pgp.hold.released',
        );
    });

    it('says a release refused for want of a confirmation at its button, in sight', async () => {
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = scrolled;
        await render({ releasable: true });
        button('account.pgp.hold.release')!.click();
        await settle();
        button('account.pgp.hold.release_confirm')!.click();
        await settle();
        const options = inertia.router.delete.mock.calls[0][1];
        options.onError({ confirmation: 'confirm again' });
        await options.onFinish();
        await settle();

        const alert = document.querySelector('[role="alert"]')!;
        expect(alert.textContent?.trim()).toBe('confirm again');
        expect(scrolled.mock.contexts).toContain(alert);
        expect(document.activeElement).toBe(button('account.pgp.hold.release'));
    });

    it.each([
        [true, true],
        [false, false],
    ])(
        'offers going on without a key only where it lets mail out (%s)',
        async (releasable, offers) => {
            await render({ releasable });

            expect(button('account.pgp.hold.release') !== undefined).toBe(
                offers,
            );
            expect(button('account.pgp.hold.store')).toBeDefined();
            expect(
                document.body.textContent?.includes(
                    'account.pgp.hold.withheld',
                ),
            ).toBe(!offers);
        },
    );
});
