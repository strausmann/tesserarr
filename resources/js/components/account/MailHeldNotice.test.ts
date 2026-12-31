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

async function render(withheld: boolean): Promise<void> {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(MailHeldNotice as Component<Record<string, unknown>>, {
        target: document.body,
        props: { withheld },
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
        await render(false);
        document.body.append(field);

        button('account.pgp.hold.store')!.click();

        expect(document.activeElement).toBe(field);
    });

    it('goes on without a key only after a second click and a fresh confirmation', async () => {
        await render(false);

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

    it('offers only a key where mail without one is withheld anyway', async () => {
        await render(true);

        expect(button('account.pgp.hold.release')).toBeUndefined();
        expect(button('account.pgp.hold.store')).toBeDefined();
        expect(document.body.textContent).toContain(
            'account.pgp.hold.withheld',
        );
    });
});
