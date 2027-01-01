// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { router } from '@inertiajs/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());

vi.mock('svelte-sonner', () => ({ toast: { error } }));

import { sayRefused } from './refused-request';

beforeEach(() => error.mockReset());

function httpException(status: number): Event {
    const event = new CustomEvent('inertia:httpException', {
        cancelable: true,
        detail: { response: { status } },
    });
    document.dispatchEvent(event);

    return event;
}

describe('sayRefused', () => {
    it('says a refusal of size, shape or address with a toast, in place of the window of Inertia (the real router)', () => {
        const stop = sayRefused(router);

        for (const [status, text] of [
            [413, 'request.too_large'],
            [415, 'request.not_accepted'],
            [411, 'request.not_accepted'],
            [414, 'request.address_too_long'],
        ] as const) {
            error.mockReset();
            expect(httpException(status).defaultPrevented).toBe(true);
            expect(error).toHaveBeenCalledExactlyOnceWith(text, {
                id: 'request-refused',
            });
        }

        stop();
        expect(httpException(413).defaultPrevented).toBe(false);
    });

    it('leaves every other answer to Inertia', () => {
        const stop = sayRefused(router);

        for (const status of [400, 403, 404, 429, 500]) {
            expect(httpException(status).defaultPrevented).toBe(false);
        }
        expect(error).not.toHaveBeenCalled();

        stop();
    });
});
