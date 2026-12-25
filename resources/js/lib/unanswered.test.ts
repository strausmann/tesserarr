// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { describe, expect, it, vi } from 'vitest';
import { sayUnanswered } from './unanswered';

describe('a visit or form without an answer', () => {
    it('is watched from the start of the application', async () => {
        // The entry file starts Inertia and cannot be imported here: its text is read.
        const entry = (await import('../app.ts?raw')).default;

        expect(entry).toMatch(/^sayUnanswered\(router\);$/m);
    });

    it('is told with one toast, and counts as handled', () => {
        const error = vi.spyOn(toast, 'error').mockReturnValue(1);
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        const target = new EventTarget();
        const stop = sayUnanswered({
            on: (name, handler) => {
                target.addEventListener(name, handler);

                return () => target.removeEventListener(name, handler);
            },
        });
        const failure = new Event('networkError', { cancelable: true });

        target.dispatchEvent(failure);

        expect(failure.defaultPrevented).toBe(true);
        expect(error).toHaveBeenCalledWith(expect.any(String), {
            id: 'request-failed',
        });
        stop();
        target.dispatchEvent(new Event('networkError'));
        expect(error).toHaveBeenCalledTimes(1);
    });
});
