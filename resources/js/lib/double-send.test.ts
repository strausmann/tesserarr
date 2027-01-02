// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { beforeEach, describe, expect, it, vi } from 'vitest';
import { dialogOpened, watchDoubleSends } from './double-send';

const toasts = vi.hoisted(() => ({ info: vi.fn(), dismiss: vi.fn() }));
vi.mock('svelte-sonner', () => ({ toast: toasts }));

const cancelAll = vi.fn();

type Handler = (event: CustomEvent) => boolean | void;

const handlers: Record<string, Handler> = {};
let stop: () => void;

const router = {
    on: (type: string, handler: Handler) => {
        handlers[type] = handler;

        return () => delete handlers[type];
    },
    cancelAll,
} as never;

type Visit = {
    id: string;
    method: string;
    url: URL;
    data: unknown;
    async?: boolean;
};

const visit = (over: Partial<Visit> = {}): Visit => ({
    id: 'a',
    method: 'post',
    url: new URL('https://example.invalid/roles'),
    data: { name: 'Helpers' },
    ...over,
});

const emit = (type: string, of: Visit) =>
    handlers[type]?.(new CustomEvent(type, { detail: { visit: of } }));

/** Sends the visit; false when it was held back. */
function send(of: Visit): boolean {
    if (emit('before', of) === false) {
        return false;
    }
    emit('start', of);

    return true;
}

beforeEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
    cancelAll.mockReset();
    toasts.info.mockReset();
    toasts.dismiss.mockReset();
    stop?.();
    stop = watchDoubleSends(router);
});

describe('a second send of what is still on its way', () => {
    it('is held back, until the first one is done', () => {
        expect(send(visit())).toBe(true);
        expect(send(visit({ id: 'b' }))).toBe(false);

        emit('finish', visit());

        expect(send(visit({ id: 'c' }))).toBe(true);
    });

    it.each([
        ['other data', { data: { name: 'Others' } }],
        ['another address', { url: new URL('https://example.invalid/users') }],
        ['another method', { method: 'put' }],
        ['a background request', { async: true }],
    ])('is not one with %s', (_, over) => {
        send(visit());

        expect(send(visit({ id: 'b', ...over }))).toBe(true);
    });

    it.each([
        ['a page being read', { method: 'get' }],
        ['files, which cannot be compared', { data: new FormData() }],
    ])('leaves %s alone', (_, over) => {
        send(visit(over));

        expect(send(visit({ id: 'b', ...over }))).toBe(true);
    });

    it('is forgotten when it was never started', () => {
        // Another listener may cancel a visit that passed here.
        emit('before', visit());

        expect(send(visit({ id: 'b' }))).toBe(true);
    });
});

describe('a request without an answer', () => {
    const inDialog = (id: string) =>
        (document.body.innerHTML = `<div id="${id}" role="dialog" aria-modal="true"></div>`);

    it('is given up when its dialog is opened anew, and the change can be sent again', () => {
        inDialog('d1');
        send(visit());

        dialogOpened('d1');

        expect(cancelAll).toHaveBeenCalledWith({
            async: false,
            prefetch: false,
        });
        expect(toasts.info).toHaveBeenCalledWith('request.given_up', {
            id: 'request-given-up',
        });
        expect(toasts.dismiss).toHaveBeenCalledWith('still-sending');
        expect(send(visit({ id: 'b' }))).toBe(true);
    });

    it('is no longer said to be on its way once it is answered', () => {
        send(visit());
        emit('finish', visit());

        expect(toasts.dismiss).toHaveBeenCalledWith('still-sending');
    });

    it('is not touched by another dialog, nor once it is answered', () => {
        inDialog('d1');
        send(visit());

        dialogOpened('d2');
        emit('finish', visit());
        dialogOpened('d1');

        expect(cancelAll).not.toHaveBeenCalled();
    });

    it('is said to be on its way for a press that comes later, not for a double click', () => {
        vi.useFakeTimers();
        send(visit());

        vi.advanceTimersByTime(300);
        expect(send(visit({ id: 'b' }))).toBe(false);
        expect(toasts.info).not.toHaveBeenCalled();

        vi.advanceTimersByTime(700);
        expect(send(visit({ id: 'c' }))).toBe(false);
        expect(toasts.info).toHaveBeenCalledWith('request.still_sending', {
            id: 'still-sending',
        });
    });
});
