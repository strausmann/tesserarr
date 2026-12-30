// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, unmount } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import DoorDialog from '@/components/DoorDialog.svelte';
import { inlineFetch } from './app-api';
import { door, doorPage, onStay, resetDoor, watchDoor } from './door.svelte';
import type { DoorSource } from './door.svelte';
import * as page from './reload';
import { appFetch } from './updates.svelte';

const answer = (status: number, body: string): void => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(body, { status })),
    );
};

const required = (next: string, background = true): string =>
    JSON.stringify({ error: 'mfa_required', next, background });

beforeEach(() => resetDoor());

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('a 403 mfa_required on an open page', () => {
    it.each(['challenge', 'enroll'])(
        'asks for the factor (%s) and hands the answer on unread',
        async (next) => {
            answer(403, required(next));

            const first = await appFetch('/api/v1/app/anything');

            expect(door.next).toBe(next);
            expect(await first.json()).toEqual(JSON.parse(required(next)));
        },
    );

    it('asks once per page: later requests in the background stay quiet', async () => {
        answer(403, required('challenge'));
        await inlineFetch('/confirmation/add_passkey');
        door.next = null;

        await appFetch('/api/v1/app/anything');
        expect(door.next).toBeNull();

        vi.spyOn(doorPage, 'path').mockReturnValue('/another');
        await appFetch('/api/v1/app/anything');
        expect(door.next).toBe('challenge');
    });

    it('asks again every time for what somebody pressed', async () => {
        answer(403, required('challenge', false));

        for (let press = 0; press < 3; press++) {
            await appFetch('/api/v1/app/anything', { method: 'POST' });
            expect(door.next).toBe('challenge');
            door.next = null;
        }
    });

    it('hands the refusal to a page without the dialog, as long as it listens', async () => {
        vi.spyOn(doorPage, 'path').mockReturnValue('/invite');
        answer(403, required('enroll', false));
        const listener = vi.fn();
        const stop = onStay(listener);

        await appFetch('/invite/reserve', { method: 'POST' });
        stop();
        await appFetch('/invite/reserve', { method: 'POST' });

        expect(listener.mock.calls).toEqual([['enroll']]);
        expect(door.next).toBeNull();
    });

    it.each([
        ['another 403', 403, '{"error":"forbidden"}'],
        ['a 403 that is no JSON', 403, '<html></html>'],
        ['an unknown next step', 403, required('../elsewhere')],
        ['another status', 401, required('challenge')],
    ])('says nothing on %s', async (_name, status, body) => {
        answer(status, body);

        await appFetch('/api/v1/app/anything');

        expect(door.next).toBeNull();
    });

    it.each(['/mfa/challenge', '/invite', '/email/confirm'])(
        'says nothing on %s',
        async (path) => {
            vi.spyOn(doorPage, 'path').mockReturnValue(path);
            answer(403, required('challenge'));

            await appFetch('/broadcasting/auth');

            expect(door.next).toBeNull();
        },
    );

    it('asks for a form or reload of Inertia too, and keeps its error window closed', () => {
        type Handler = Parameters<DoorSource['on']>[1];
        let handler: Handler = () => undefined;
        watchDoor({
            on: (_event, given) => {
                handler = given;

                return () => undefined;
            },
        });
        const send = (status: number, data: unknown) => {
            const event = new CustomEvent('httpException', {
                cancelable: true,
                detail: { response: { status, data } },
            });
            handler(event);

            return event.defaultPrevented;
        };

        expect(send(403, '{"error":"forbidden"}')).toBe(false);
        expect(send(500, required('challenge'))).toBe(false);
        expect(door.next).toBeNull();
        expect(send(403, required('challenge'))).toBe(true);
        expect(door.next).toBe('challenge');
    });
});

describe('the dialog', () => {
    const button = (name: string): HTMLButtonElement =>
        [...document.querySelectorAll('button')].find(
            (b) => b.textContent!.trim() === name,
        )!;

    it('loads the page anew only on "Continue", and "Later" leaves everything as it is', () => {
        const reload = vi
            .spyOn(page, 'reload')
            .mockImplementation(() => undefined);
        const component = mount(DoorDialog, { target: document.body });
        expect(document.querySelector('[role="dialog"]')).toBeNull();

        door.next = 'challenge';
        flushSync();
        expect(document.querySelector('[role="dialog"]')).not.toBeNull();
        expect(reload).not.toHaveBeenCalled();
        button('mfa.door.later').click();
        flushSync();
        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(reload).not.toHaveBeenCalled();

        door.next = 'challenge';
        flushSync();
        button('mfa.door.continue').click();
        expect(reload).toHaveBeenCalledOnce();

        // The close button of every dialog does what "Later" does.
        document.querySelector<HTMLElement>('[data-dialog-close]')!.click();
        flushSync();
        expect(door.next).toBeNull();

        void unmount(component);
    });
});
