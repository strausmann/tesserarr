// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, expect, it, vi } from 'vitest';
import { noteFieldErrors } from './passkey-refusal';

afterEach(() => vi.unstubAllGlobals());

it('notes the errors of a refusal on its way past, and puts fetch back', async () => {
    const through = vi.fn(
        async () =>
            new Response(JSON.stringify({ errors: { username: ['Taken.'] } }), {
                status: 422,
            }),
    );
    vi.stubGlobal('fetch', through);
    const noted = vi.fn();

    const answer = await noteFieldErrors(async () => {
        const response = await fetch('/options');

        // The caller still reads the body.
        return response.json();
    }, noted);

    expect(noted).toHaveBeenCalledExactlyOnceWith({ username: ['Taken.'] });
    expect(answer).toEqual({ errors: { username: ['Taken.'] } });
    expect(through).toHaveBeenCalledTimes(1);
    expect(globalThis.fetch).toBe(through);
});

it('puts fetch back when the ceremony fails, and notes nothing of another answer', async () => {
    const through = vi.fn(async () => new Response('oops', { status: 500 }));
    vi.stubGlobal('fetch', through);
    const noted = vi.fn();

    await expect(
        noteFieldErrors(async () => {
            await fetch('/options');
            throw new Error('no passkey');
        }, noted),
    ).rejects.toThrow('no passkey');

    expect(noted).not.toHaveBeenCalled();
    expect(globalThis.fetch).toBe(through);
});
