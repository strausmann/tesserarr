// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { Passkeys } from '@laravel/passkeys';
import { appHeaders, inlineFetch } from './app-api';
import { isThrottled, retryAfter, throttledText } from './throttled';
import { requestFailedText } from './unanswered';
import { appFetch } from './updates.svelte';

/**
 * Second factors of the own account (task 12): setting up the authenticator
 * app in three steps (a new secret, its QR code and key, the first code),
 * removing it, and the challenge of a signed-in session that has not proved
 * its factor yet (App\Http\Controllers\Mfa\MfaController). Each change asks
 * for a fresh second factor first (lib/confirmation.svelte.ts); the server
 * checks it again.
 */
export type MfaWay = 'passkey' | 'totp' | 'recovery';

/** `field` names the input the server judged and refused; it is '' for anything else, which is no fault of an input. */
export type MfaResult =
    | { ok: true }
    | { ok: false; field: string; message: string };

export type TotpSetup = { qr: string; key: string };

type Send = typeof fetch;

/** Never throws: a request without an answer (offline, a restart) reads like a server that is unavailable. */
const request = async (
    send: Send,
    url: string,
    method: 'GET' | 'POST' | 'DELETE',
    body?: unknown,
): Promise<Response> => {
    try {
        return await send(url, {
            method,
            credentials: 'same-origin',
            headers: appHeaders(),
            ...(body === undefined ? {} : { body: JSON.stringify(body) }),
        });
    } catch {
        return new Response(null, { status: 503 });
    }
};

/** The first message of a refusal: a validation error under one of $fields, or the answer's message. */
async function refusal(
    response: Response,
    fields: string[],
): Promise<MfaResult> {
    let field = '';
    let message = '';
    // The rate limit is no wrong code: its own text, with the wait (lib/throttled.ts), shown where the refusal is.
    if (isThrottled(response.status)) {
        return {
            ok: false,
            field,
            message: throttledText(retryAfter(response.headers)),
        };
    }
    // A fault of the server carries its own English text ("Server Error"): not for the person.
    if (response.status >= 500) {
        return { ok: false, field, message: requestFailedText() };
    }
    try {
        const body = (await response.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        for (const name of fields) {
            const first = body.errors?.[name]?.[0];
            if (first) {
                field = name;
                message = first;
                break;
            }
        }
        message ||= body.message ?? '';
    } catch {
        // No JSON: the caller shows its own message.
    }

    return { ok: false, field, message };
}

/**
 * Starts setting up the authenticator app: a new secret, not active until its
 * first code is confirmed. `replace` sets it up anew; the old app stops
 * counting until then (App\Mfa\EnableTwoFactorWithoutFortifyCodes).
 */
export async function startTotp(
    replace: boolean,
    send: Send = inlineFetch,
): Promise<MfaResult> {
    const response = await request(
        send,
        '/user/two-factor-authentication',
        'POST',
        replace ? { force: true } : {},
    );

    return response.ok ? { ok: true } : refusal(response, ['confirmation']);
}

/** The QR code (SVG) and the key of the secret being set up; null when the server refuses. */
export async function totpSetup(
    send: Send = inlineFetch,
): Promise<TotpSetup | { throttled: string } | null> {
    const [qr, key] = await Promise.all([
        request(send, '/user/two-factor-qr-code', 'GET'),
        request(send, '/user/two-factor-secret-key', 'GET'),
    ]);
    const limited = [qr, key].find((r) => isThrottled(r.status));
    if (limited) {
        return { throttled: throttledText(retryAfter(limited.headers)) };
    }
    if (!qr.ok || !key.ok) {
        return null;
    }
    const svg = ((await qr.json().catch(() => ({}))) as { svg?: unknown }).svg;
    const secret = (
        (await key.json().catch(() => ({}))) as { secretKey?: unknown }
    ).secretKey;

    return typeof svg === 'string' && typeof secret === 'string'
        ? { qr: svg, key: secret }
        : null;
}

/** Confirms the new secret with its first code; it counts from then on. */
export async function confirmTotp(
    code: string,
    send: Send = inlineFetch,
): Promise<MfaResult> {
    const response = await request(
        send,
        '/user/confirmed-two-factor-authentication',
        'POST',
        { code: code.replace(/\s+/g, '') },
    );

    return response.ok ? { ok: true } : refusal(response, ['code']);
}

/** Removes the authenticator app (refused for the last factor of an account that needs one). */
export async function removeTotp(send: Send = inlineFetch): Promise<MfaResult> {
    const response = await request(
        send,
        '/user/two-factor-authentication',
        'DELETE',
    );

    return response.ok ? { ok: true } : refusal(response, ['second_factor']);
}

/** Proves the factor of a signed-in session with a passkey of the account; resolves to where to go next. */
export async function challengeWithPasskey(
    verify: typeof Passkeys.verify = (o) => Passkeys.verify(o),
): Promise<string> {
    const answer = (await verify({
        routes: {
            options: '/mfa/challenge/passkey/options',
            submit: '/mfa/challenge/passkey',
        },
    })) as unknown as { redirect?: unknown };

    return typeof answer?.redirect === 'string' ? answer.redirect : '/';
}

/** Could $value be a recovery code (`xxxxx-xxxxx`, case, spaces and the dash do not matter)? */
export function isRecoveryCode(value: string): boolean {
    return /^[a-hj-km-np-z2-9]{10}$/i.test(value.replace(/[\s-]+/g, ''));
}

/**
 * The new recovery codes, once (a second call answers null). Fetched as JSON
 * so they never land in the page props that the browser history keeps.
 * 'failed' when no usable answer came: that is not "nothing to show".
 */
export async function freshRecoveryCodes(
    send: Send = (input, init) => appFetch(input, init),
): Promise<string[] | null | 'failed'> {
    const response = await request(
        send,
        '/account/recovery-codes/fresh',
        'GET',
    );
    const body = response.ok
        ? ((await response.json().catch(() => null)) as {
              codes?: unknown;
          } | null)
        : null;
    if (body === null) {
        return 'failed';
    }

    return Array.isArray(body.codes)
        ? body.codes.filter((c): c is string => typeof c === 'string')
        : null;
}

/** The codes as a text file: one per line, with a heading naming the instance. */
export function codesAsText(codes: string[], heading: string): string {
    return `${heading}\n\n${codes.join('\n')}\n`;
}

/** What an operator removes of another account (App\Mfa\FactorReset). */
export type ResetFactor =
    | { factor: 'totp' }
    | { factor: 'passkey'; passkey: number }
    | { factor: 'all' };

export type ResetResult =
    | { ok: true; url: string; mail: string }
    | {
          ok: false;
          reason:
              | 'privilege_escalation'
              | 'not_there'
              | 'own_account'
              | 'throttled'
              | 'failed';
          /** The text of the rate limit with its wait, for `reason` "throttled". */
          message?: string;
      };

/**
 * Removes a second factor of another account together with a recovery
 * invitation for it (Spec 9.3); the link of the invitation comes back once.
 */
export async function resetFactor(
    userId: number,
    what: ResetFactor,
    sendMail: boolean,
    send: Send = inlineFetch,
): Promise<ResetResult> {
    const response = await request(
        send,
        `/api/v1/app/users/${userId}/factors/reset`,
        'POST',
        { ...what, send_mail: sendMail },
    );
    if (isThrottled(response.status)) {
        return {
            ok: false,
            reason: 'throttled',
            message: throttledText(retryAfter(response.headers)),
        };
    }
    let body: { url?: unknown; mail?: unknown; message?: unknown } = {};
    try {
        body = (await response.json()) as typeof body;
    } catch {
        // No JSON: reported as failed below.
    }
    if (response.ok && typeof body.url === 'string') {
        return {
            ok: true,
            url: body.url,
            mail: typeof body.mail === 'string' ? body.mail : 'none',
        };
    }
    const reason =
        body.message === 'privilege_escalation' ||
        body.message === 'not_there' ||
        body.message === 'own_account'
            ? body.message
            : 'failed';

    return { ok: false, reason };
}
