// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { beforeEach, describe, expect, it } from 'vitest';
import { watchDoubleSends } from './double-send';

type Handler = (event: CustomEvent) => boolean | void;

const handlers: Record<string, Handler> = {};
let stop: () => void;

const router = {
    on: (type: string, handler: Handler) => {
        handlers[type] = handler;

        return () => delete handlers[type];
    },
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
