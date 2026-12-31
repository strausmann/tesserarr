// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { FolderRow, FoldersAnswer } from '@/lib/connections';

const inertia = vi.hoisted(() => ({
    page: {
        props: {} as Record<string, unknown>,
        url: '/admin/connections/st',
    },
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
}));

const { default: SyncthingFolders } = await import('./SyncthingFolders.svelte');

let app: ReturnType<typeof mount> | undefined;

const folder = (over: Partial<FolderRow> = {}): FolderRow => ({
    id: 'abcd-1234',
    label: 'Photos',
    type: 'sendreceive' as const,
    paused: false,
    state: 'idle' as const,
    problem: false,
    need_bytes: 0,
    pull_errors: 0,
    ...over,
});

async function render(
    load: (slug: string) => Promise<FoldersAnswer | null | 'throttled'>,
) {
    inertia.page.props = { translations: {}, errors: {} };
    app = mount(SyncthingFolders, {
        target: document.body,
        props: { slug: 'st', load },
    });
    flushSync();
    await tick();
    await tick();
}

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    document.body.innerHTML = '';
});

describe('SyncthingFolders', () => {
    it('asks for the folders of its connection once, and lists them with their state', async () => {
        const load = vi.fn(async () => ({
            ok: true as const,
            partial: false,
            truncated: false,
            folders: [
                folder(),
                folder({ id: 'x', label: 'Archive', state: 'paused' }),
            ],
        }));
        await render(load);

        expect(load).toHaveBeenCalledTimes(1);
        expect(load).toHaveBeenCalledWith('st');
        const rows = document.querySelectorAll('li.tr-cardrow');
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain('Photos');
        expect(rows[1].textContent).toContain(
            'connections.folders.state.paused',
        );
    });

    it('stays up when two folders carry the same ID, and names folders it left out', async () => {
        const load = vi.fn(async () => ({
            ok: true as const,
            partial: false,
            truncated: false,
            skipped: 2,
            folders: [folder(), folder({ label: 'Again' })],
        }));
        await render(load);

        expect(document.querySelectorAll('li.tr-cardrow')).toHaveLength(2);
        expect(document.body.textContent).toContain(
            'connections.folders.skipped',
        );
    });

    it('keeps only folders with a problem when the switch is on, and says so when none is left', async () => {
        await render(async () => ({
            ok: true as const,
            partial: false,
            truncated: false,
            folders: [
                folder(),
                folder({
                    id: 'e',
                    label: 'Broken',
                    state: 'error',
                    problem: true,
                }),
            ],
        }));
        const toggle = document.querySelector<HTMLInputElement>(
            'input[role="switch"]',
        )!;

        toggle.click();
        flushSync();
        const rows = document.querySelectorAll('li.tr-cardrow');
        expect(rows).toHaveLength(1);
        expect(rows[0].textContent).toContain('Broken');
    });

    it('says that no folder has a problem instead of showing an empty list', async () => {
        await render(async () => ({
            ok: true as const,
            partial: false,
            truncated: false,
            folders: [folder()],
        }));

        document
            .querySelector<HTMLInputElement>('input[role="switch"]')!
            .click();
        flushSync();

        expect(document.querySelectorAll('li.tr-cardrow')).toHaveLength(0);
        expect(document.body.textContent).toContain(
            'connections.folders.no_problems',
        );
    });

    it('reports an unreachable instance by its class, never in other words', async () => {
        await render(async () => ({
            ok: false as const,
            error_class: 'refused',
        }));

        expect(document.body.textContent).toContain(
            'connections.error.refused',
        );
        expect(document.querySelectorAll('li.tr-cardrow')).toHaveLength(0);
    });

    it('says when no answer arrived and asks again on request', async () => {
        const load = vi
            .fn<(slug: string) => Promise<FoldersAnswer | null | 'throttled'>>()
            .mockResolvedValueOnce(null)
            .mockResolvedValueOnce({
                ok: true,
                partial: false,
                truncated: false,
                folders: [],
            });
        await render(load);
        expect(document.body.textContent).toContain(
            'connections.folders.network',
        );

        document.querySelector<HTMLButtonElement>('button.tr-button')!.click();
        await tick();
        await tick();

        expect(load).toHaveBeenCalledTimes(2);
        expect(document.body.textContent).toContain(
            'connections.folders.empty',
        );
    });

    it('names a partial and a truncated list, and shows long names without an own row for the id', async () => {
        const long = 'L'.repeat(300);
        await render(async () => ({
            ok: true as const,
            partial: true,
            truncated: true,
            folders: [folder({ id: long, label: long })],
        }));

        expect(document.body.textContent).toContain(
            'connections.folders.partial',
        );
        expect(document.body.textContent).toContain(
            'connections.folders.truncated',
        );
        expect(document.querySelectorAll('li.tr-cardrow')).toHaveLength(1);
    });

    it('lets the answer of an older request not overwrite a newer one', async () => {
        let first!: (v: FoldersAnswer) => void;
        const load = vi
            .fn<(slug: string) => Promise<FoldersAnswer | null | 'throttled'>>()
            .mockImplementationOnce(
                () => new Promise((resolve) => (first = resolve)),
            )
            .mockResolvedValueOnce({
                ok: true,
                partial: false,
                truncated: false,
                folders: [folder({ label: 'Newer' })],
            });
        inertia.page.props = { translations: {}, errors: {} };
        app = mount(SyncthingFolders, {
            target: document.body,
            props: { slug: 'st', load },
        });
        await tick();

        // The button is disabled while loading; ask again the way a reload would.
        const button =
            document.querySelector<HTMLButtonElement>('button.tr-button')!;
        button.disabled = false;
        button.click();
        await tick();
        await tick();
        first({
            ok: true,
            partial: false,
            truncated: false,
            folders: [folder({ label: 'Older' })],
        });
        await tick();
        await tick();

        expect(document.body.textContent).toContain('Newer');
        expect(document.body.textContent).not.toContain('Older');
    });

    it('does not claim "no problem" when the state of some folders is not known', async () => {
        await render(async () => ({
            ok: true as const,
            partial: true,
            truncated: false,
            folders: [
                folder(),
                folder({ id: 'u', label: 'Unread', state: 'unknown' }),
            ],
        }));

        document
            .querySelector<HTMLInputElement>('input[role="switch"]')!
            .click();
        flushSync();

        expect(document.body.textContent).toContain(
            'connections.folders.no_problems_unknown',
        );
        expect(document.body.textContent).not.toMatch(
            /connections\.folders\.no_problems(?!_unknown)/,
        );
    });

    it('asks again while the server says pending, and shows the answer when it comes', async () => {
        vi.useFakeTimers();
        try {
            const load = vi
                .fn<
                    (
                        slug: string,
                    ) => Promise<FoldersAnswer | null | 'throttled'>
                >()
                .mockResolvedValueOnce({ pending: true })
                .mockResolvedValue({
                    ok: true as const,
                    partial: false,
                    truncated: false,
                    folders: [folder({ label: 'Arrived' })],
                });
            await render(load);
            expect(load).toHaveBeenCalledTimes(1);
            expect(document.body.textContent).not.toContain('Arrived');

            await vi.advanceTimersByTimeAsync(4100);
            flushSync();

            expect(load).toHaveBeenCalledTimes(2);
            expect(document.body.textContent).toContain('Arrived');
        } finally {
            vi.useRealTimers();
        }
    });

    it('gives up after 15 pending answers and says the satellite did not answer', async () => {
        vi.useFakeTimers();
        try {
            const load = vi.fn(async () => ({ pending: true as const }));
            await render(load);

            await vi.advanceTimersByTimeAsync(4100 * 16);
            flushSync();

            expect(load).toHaveBeenCalledTimes(16);
            expect(document.body.textContent).toContain(
                'connections.error.satellite_timeout',
            );
        } finally {
            vi.useRealTimers();
        }
    });
});
