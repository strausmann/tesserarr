// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync } from 'svelte';
import { describe, expect, it, vi } from 'vitest';
import { effectRoot } from './effect-root.svelte';

const handlers = vi.hoisted(() => ({
    map: new Map<string, () => void>(),
    off: vi.fn(),
}));

vi.mock('@inertiajs/svelte', () => ({
    router: {
        on: (name: string, fn: () => void) => {
            handlers.map.set(name, fn);

            return handlers.off;
        },
    },
}));

const { useReloadFailure } = await import('./reload-failure.svelte');

describe('useReloadFailure', () => {
    it('knows a failed reload, keeps the time of the data it still shows, and forgets it at the next one', () => {
        let clock = new Date('2026-12-23T10:00:00Z');
        let failure!: ReturnType<typeof useReloadFailure>;
        const stop = effectRoot(() => {
            failure = useReloadFailure(() => clock);
        });
        flushSync();

        expect(failure.since()).toBeNull();

        clock = new Date('2026-12-23T10:05:00Z');
        handlers.map.get('networkError')?.();
        expect(failure.since()?.toISOString()).toBe('2026-12-23T10:00:00.000Z');

        handlers.map.get('success')?.();
        expect(failure.since()).toBeNull();

        handlers.map.get('httpException')?.();
        expect(failure.since()?.toISOString()).toBe('2026-12-23T10:05:00.000Z');

        // With a message on a field Inertia calls a reload that arrived an error.
        handlers.map.get('error')?.();
        expect(failure.since()).toBeNull();

        stop();
        expect(handlers.off).toHaveBeenCalledTimes(4);
    });
});
