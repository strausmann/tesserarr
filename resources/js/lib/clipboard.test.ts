// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());
vi.mock('svelte-sonner', () => ({ toast: { error } }));
vi.mock('@inertiajs/svelte', () => ({
    page: { props: { translations: {} } },
}));

const { copyText } = await import('./clipboard');

/** What the browser's copy command saw selected. */
let selected: string[] = [];

function command(works: boolean): ReturnType<typeof vi.fn> {
    const exec = vi.fn(() => {
        const field = document.activeElement as HTMLTextAreaElement;
        selected.push(
            field.value.slice(field.selectionStart, field.selectionEnd),
        );

        return works;
    });
    Object.defineProperty(document, 'execCommand', {
        configurable: true,
        value: exec,
    });

    return exec;
}

beforeEach(() => {
    selected = [];
    error.mockClear();
    document.body.innerHTML =
        '<div role="dialog"><button type="button">copy</button></div>';
    document.querySelector('button')!.focus();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('copying a text', () => {
    it('uses the clipboard of the browser where there is one', async () => {
        const writeText = vi.fn(async () => {});
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const exec = command(true);

        await copyText('alpha\nbeta');

        expect(writeText).toHaveBeenCalledWith('alpha\nbeta');
        expect(exec).not.toHaveBeenCalled();
    });

    it.each([
        ['has no clipboard (plain http)', {}],
        [
            'refuses to write',
            {
                clipboard: {
                    writeText: async () => {
                        throw new Error('denied');
                    },
                },
            },
        ],
    ])(
        'copies through a selected field when the browser %s',
        async (_, nav) => {
            vi.stubGlobal('navigator', nav);
            command(true);

            await copyText('alpha\nbeta');

            expect(selected).toEqual(['alpha\nbeta']);
            // The field is gone again and the button has its focus back.
            expect(document.querySelector('textarea')).toBeNull();
            expect(document.activeElement?.tagName).toBe('BUTTON');
            expect(error).not.toHaveBeenCalled();
        },
    );

    it('keeps the field inside the dialog, whose focus trap would not let it out', async () => {
        vi.stubGlobal('navigator', {});
        const parents: (string | null | undefined)[] = [];
        Object.defineProperty(document, 'execCommand', {
            configurable: true,
            value: () => {
                parents.push(
                    document
                        .querySelector('textarea')
                        ?.parentElement?.getAttribute('role'),
                );

                return true;
            },
        });

        await copyText('x');

        expect(parents).toEqual(['dialog']);
    });

    it('says so when neither way works', async () => {
        vi.stubGlobal('navigator', {});
        command(false);

        await expect(copyText('alpha')).rejects.toThrow();

        expect(error).toHaveBeenCalledWith('common.copy_failed');
        expect(document.querySelector('textarea')).toBeNull();
    });
});
