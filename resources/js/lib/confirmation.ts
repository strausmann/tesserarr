// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { Passkeys } from '@laravel/passkeys';
import { appHeaders, inlineFetch } from './app-api';
import { serverWords } from './server-words';
import { isThrottled, retryAfter, throttledText } from './throttled';
import { appFetch } from './updates.svelte';

/**
 * A fresh second factor for one security change (task 11, App\Mfa\ConfirmationProof):
 * the dialog "Bestätigen" asks which ways the account has for the change,
 * then confirms with a passkey, a code of the authenticator app, or (only to
 * set up the first second factor) the password, or for an account without a
 * password the fresh OIDC sign-in of this session (task 13). The proof stays in the
 * session for that one change and at most five minutes.
 */
export type SecurityAction =
    | 'add_passkey'
    | 'remove_passkey'
    | 'rename_passkey'
    | 'change_password'
    | 'setup_totp'
    | 'remove_totp'
    | 'regenerate_recovery_codes'
    | 'link_identity'
    | 'change_email'
    | 'account_email'
    | 'issue_token'
    | 'mail_settings'
    | 'pgp_key'
    | 'oidc_provider'
    | 'plex_sign_in'
    | 'header_sign_in'
    | 'satellite_connection'
    | 'connection_address'
    | 'remove_account'
    | 'recovery_link'
    | 'reset_factors'
    | 'change_role'
    | 'mfa_policy'
    | 'allow_sign_in'
    | 'answer_recovery';

export type ProofKind =
    | 'passkey'
    | 'totp'
    | 'password_bootstrap'
    | 'upstream_bootstrap';

const KINDS: readonly ProofKind[] = [
    'passkey',
    'totp',
    'password_bootstrap',
    'upstream_bootstrap',
];

/** `field` names the input the server judged and refused; it is '' for anything else, which is no fault of an input. */
export type ConfirmResult =
    | { ok: true }
    | { ok: false; field: string; message: string };

type Send = typeof fetch;

const json = (
    send: Send,
    url: string,
    method: 'GET' | 'POST',
    body?: unknown,
) =>
    send(url, {
        method,
        credentials: 'same-origin',
        headers: appHeaders(),
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });

export type ConfirmationState = { confirmed: boolean; kinds: ProofKind[] };

/** The server answered the lookup of the ways with an error, not with the ways. */
export class LookupError extends Error {
    constructor(readonly status: number) {
        super(`confirmation lookup answered ${status}`);
    }
}

/**
 * Whether a fresh proof for $action is there, and the ways the signed-in account can confirm it. Throws when the
 * server did not say (LookupError for an error answer): "no way to confirm" must not be read from a fault.
 */
export async function confirmationState(
    action: SecurityAction,
    send: Send = (input, init) => appFetch(input, init),
): Promise<ConfirmationState> {
    const response = await json(send, `/confirmation/${action}`, 'GET');
    if (!response.ok) {
        throw new LookupError(response.status);
    }
    const body = (await response.json()) as {
        confirmed?: unknown;
        kinds?: unknown;
    };
    const kinds = Array.isArray(body.kinds)
        ? (body.kinds.filter((k) =>
              KINDS.includes(k as ProofKind),
          ) as ProofKind[])
        : [];

    return { confirmed: body.confirmed === true, kinds };
}

/** The first message of a Laravel validation answer, under one of $fields. */
async function refusal(
    response: Response,
    fields: string[],
): Promise<ConfirmResult> {
    let message = '';
    let field = '';
    // The rate limit is no wrong code: its own text, with the wait (lib/throttled.ts), shown in the dialog.
    if (isThrottled(response.status)) {
        return {
            ok: false,
            field,
            message: throttledText(retryAfter(response.headers)),
        };
    }
    let said: unknown;
    try {
        const body = (await response.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        said = body.message;
        for (const name of fields) {
            const first = body.errors?.[name]?.[0];
            if (first) {
                field = name;
                message = first;
                break;
            }
        }
    } catch {
        // No JSON: our own words below.
    }
    message ||= serverWords(response.status, said);

    return { ok: false, field, message };
}

/** Confirms with a code of the authenticator app (6 digits). */
export async function confirmWithCode(
    action: SecurityAction,
    code: string,
    send: Send = inlineFetch,
): Promise<ConfirmResult> {
    const response = await json(send, `/confirmation/${action}/totp`, 'POST', {
        code: code.replace(/\s+/g, ''),
    });

    return response.ok ? { ok: true } : refusal(response, ['code']);
}

/** Confirms with the password: only to set up the first second factor. */
export async function confirmWithPassword(
    action: SecurityAction,
    password: string,
    send: Send = inlineFetch,
): Promise<ConfirmResult> {
    const response = await json(
        send,
        `/confirmation/${action}/password`,
        'POST',
        { password },
    );

    return response.ok ? { ok: true } : refusal(response, ['password']);
}

/**
 * Confirms with the fresh OIDC sign-in of this session (task 13): only for
 * an account without a password and without a second factor, only to set
 * up the first one, once.
 */
export async function confirmWithUpstream(
    action: SecurityAction,
    send: Send = inlineFetch,
): Promise<ConfirmResult> {
    const response = await json(
        send,
        `/confirmation/${action}/upstream`,
        'POST',
        {},
    );

    return response.ok ? { ok: true } : refusal(response, ['upstream']);
}

/** Confirms with a passkey of the account; throws what the passkey client throws. */
export async function confirmWithPasskey(
    action: SecurityAction,
    verify: typeof Passkeys.verify = (o) => Passkeys.verify(o),
): Promise<void> {
    await verify({
        routes: {
            options: `/confirmation/${action}/passkey/options`,
            submit: `/confirmation/${action}/passkey`,
        },
    });
}

/** Is $value a complete code of the authenticator app? */
export function isCode(value: string): boolean {
    return /^[0-9]{6}$/.test(value.replace(/\s+/g, ''));
}
