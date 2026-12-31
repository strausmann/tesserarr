// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { toast } from 'svelte-sonner';
import { describe, expect, it, vi } from 'vitest';
import {
    confirmationState,
    confirmWithCode,
    confirmWithPasskey,
    confirmWithPassword,
    confirmWithUpstream,
    isCode,
    LookupError,
} from './confirmation';
import {
    confirmBeforeSubmit,
    currentConfirmation,
    ensureConfirmed,
    settleConfirmation,
} from './confirmation.svelte';
import de from '../../../lang/de.json';
import en from '../../../lang/en.json';

function answer(status: number, body: unknown = {}): typeof fetch {
    return vi.fn(
        async () => new Response(JSON.stringify(body), { status }),
    ) as unknown as typeof fetch;
}

describe('confirmationState', () => {
    it('reads whether a proof is there and keeps only known kinds', async () => {
        const send = answer(200, {
            confirmed: true,
            kinds: ['passkey', 'totp', 'telepathy'],
        });

        expect(await confirmationState('add_passkey', send)).toEqual({
            confirmed: true,
            kinds: ['passkey', 'totp'],
        });
        expect(
            (send as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0],
        ).toBe('/confirmation/add_passkey');
    });

    it('throws for an error answer instead of reading "no way to confirm" from it', async () => {
        await expect(
            confirmationState('issue_token', answer(500)),
        ).rejects.toEqual(new LookupError(500));
    });
});

describe('confirmWithCode and confirmWithPassword', () => {
    it('sends the code without spaces and reports success', async () => {
        const send = answer(200, { confirmed: true });
        expect(await confirmWithCode('remove_totp', '123 456', send)).toEqual({
            ok: true,
        });
        const init = (send as unknown as ReturnType<typeof vi.fn>).mock
            .calls[0][1] as RequestInit;
        expect(JSON.parse(init.body as string)).toEqual({ code: '123456' });
    });

    it('returns the field and message of a refusal', async () => {
        expect(
            await confirmWithCode(
                'remove_totp',
                '000000',
                answer(422, { errors: { code: ['Wrong code.'] } }),
            ),
        ).toEqual({
            ok: false,
            field: 'code',
            message: 'Wrong code.',
        });
        expect(
            await confirmWithPassword(
                'add_passkey',
                'x',
                answer(403, { message: 'Not for you.' }),
            ),
        ).toEqual({
            ok: false,
            field: 'password',
            message: 'Not for you.',
        });
    });

    it('checks the code format', () => {
        expect(isCode('123456')).toBe(true);
        expect(isCode('12 34 56')).toBe(true);
        expect(isCode('12345')).toBe(false);
        expect(isCode('abcdef')).toBe(false);
    });
});

describe('confirmWithUpstream (task 13)', () => {
    it('keeps the upstream kind and posts to its route', async () => {
        expect(
            await confirmationState(
                'setup_totp',
                answer(200, {
                    confirmed: false,
                    kinds: ['upstream_bootstrap'],
                }),
            ),
        ).toEqual({ confirmed: false, kinds: ['upstream_bootstrap'] });

        const send = answer(200, { confirmed: true });
        expect(await confirmWithUpstream('setup_totp', send)).toEqual({
            ok: true,
        });
        expect(
            (send as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0],
        ).toBe('/confirmation/setup_totp/upstream');
    });

    it('reports a refusal with the message of the server', async () => {
        expect(
            await confirmWithUpstream(
                'add_passkey',
                answer(403, { message: 'not available' }),
            ),
        ).toEqual({ ok: false, field: 'upstream', message: 'not available' });
    });
});

describe('confirmWithPasskey', () => {
    it('uses the confirmation routes of the action', async () => {
        const verify = vi.fn(async () => ({}));
        await confirmWithPasskey('pgp_key', verify as never);
        expect(verify).toHaveBeenCalledWith({
            routes: {
                options: '/confirmation/pgp_key/passkey/options',
                submit: '/confirmation/pgp_key/passkey',
            },
        });
    });
});

describe('ensureConfirmed', () => {
    it('goes on at once when a fresh proof is there', async () => {
        expect(
            await ensureConfirmed('issue_token', 'Issue', async () => ({
                confirmed: true,
                kinds: [],
            })),
        ).toBe(true);
        expect(currentConfirmation()).toBeNull();
    });

    it('opens the dialog and resolves with what the person did', async () => {
        const first = ensureConfirmed('add_passkey', 'Add', async () => ({
            confirmed: false,
            kinds: ['password_bootstrap'],
        }));
        await vi.waitFor(() =>
            expect(currentConfirmation()?.action).toBe('add_passkey'),
        );
        expect(currentConfirmation()?.kinds).toEqual(['password_bootstrap']);
        settleConfirmation(true);
        expect(await first).toBe(true);

        const second = ensureConfirmed(
            'remove_passkey',
            'Remove',
            async () => ({ confirmed: false, kinds: ['passkey'] }),
        );
        await vi.waitFor(() => expect(currentConfirmation()).not.toBeNull());
        settleConfirmation(false);
        expect(await second).toBe(false);
    });
});

describe('ensureConfirmed without an answer about the ways', () => {
    it.each([
        ['the network fails', new TypeError('offline'), 1],
        ['the server answers 500', new LookupError(500), 1],
        [
            'the rate limit answers, which has its own toast',
            new LookupError(429),
            0,
        ],
    ])(
        'confirms nothing and opens no dialog when %s',
        async (_, problem, toasts) => {
            const error = vi.spyOn(toast, 'error').mockReturnValue(1);
            vi.spyOn(console, 'warn').mockImplementation(() => {});

            expect(
                await ensureConfirmed('add_passkey', 'Add', async () => {
                    throw problem;
                }),
            ).toBe(false);
            expect(currentConfirmation()).toBeNull();
            expect(error).toHaveBeenCalledTimes(toasts);
        },
    );
});

describe('confirmBeforeSubmit', () => {
    function form(): {
        button: HTMLButtonElement;
        submitted: Array<HTMLElement | null>;
    } {
        document.body.innerHTML =
            '<form><button type="submit" name="go">Save</button></form>';
        const el = document.querySelector('form')!;
        const submitted: Array<HTMLElement | null> = [];
        el.addEventListener('submit', (e) => {
            e.preventDefault();
            submitted.push((e as SubmitEvent).submitter);
        });

        return { button: el.querySelector('button')!, submitted };
    }

    it('sends the form with its button once the change is confirmed after the click', async () => {
        const { button, submitted } = form();
        let release: (v: boolean) => void = () => {};
        const confirm = vi.fn(() => new Promise<boolean>((r) => (release = r)));
        button.addEventListener(
            'click',
            confirmBeforeSubmit(
                'change_password',
                () => 'Change',
                confirm as never,
            ),
        );

        button.click(); // dispatch ends here: currentTarget is null from now on
        expect(submitted).toEqual([]);
        release(true);
        await vi.waitFor(() => expect(submitted).toEqual([button]));
        expect(confirm).toHaveBeenCalledOnce();
    });

    it('sends nothing when the person cancels', async () => {
        const { button, submitted } = form();
        button.addEventListener(
            'click',
            confirmBeforeSubmit(
                'change_password',
                () => 'Change',
                (async () => false) as never,
            ),
        );

        button.click();
        await new Promise((r) => setTimeout(r, 0));
        expect(submitted).toEqual([]);
    });

    it('asks again for a second attempt after the first was sent', async () => {
        const { button, submitted } = form();
        const confirm = vi.fn(async () => true);
        button.addEventListener(
            'click',
            confirmBeforeSubmit(
                'change_password',
                () => 'Change',
                confirm as never,
            ),
        );

        button.click();
        await vi.waitFor(() => expect(submitted).toHaveLength(1));
        button.click();
        await vi.waitFor(() => expect(submitted).toHaveLength(2));
        expect(confirm).toHaveBeenCalledTimes(2);
    });
});

describe('the names of the actions', () => {
    const source = readFileSync(resolve(__dirname, 'confirmation.ts'), 'utf8');
    const union = source.slice(
        source.indexOf('export type SecurityAction'),
        source.indexOf('export type ProofKind'),
    );
    const names = [...union.matchAll(/'([a-z_]+)'/g)].map(
        (match) => 'confirmation.action.' + match[1],
    );

    it.each([
        ['en', en as Record<string, string>],
        ['de', de as Record<string, string>],
    ])('has a name in %s for every action a dialog asks about', (_, lines) => {
        expect(names).toContain('confirmation.action.answer_recovery');
        expect(names.filter((name) => !lines[name])).toEqual([]);
    });
});
