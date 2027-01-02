// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import {
    InvalidDomainError,
    NotSupportedError,
    PasskeyExistsError,
    ServerError,
    UserCancelledError,
} from '@laravel/passkeys';
import { t } from './i18n';
import { serverWords } from './server-words';
import { isThrottled, throttledText } from './throttled';

/**
 * What went wrong with a passkey, in words for the person (task 11).
 *
 * - `rp_mismatch`: passkeys are bound to one host (the relying party,
 *   TESSERARR_PASSKEY_RP_ID) and its subdomains. Opened under another
 *   address (an IP, a second domain), the browser refuses with a
 *   SecurityError; the message names the address that works.
 * - `cancelled`: the person closed the prompt (or it timed out).
 * - `exists`: this device holds a passkey of the account already.
 * - `unsupported`: the browser has no WebAuthn.
 * - `throttled`: the rate limit (429): its own text (lib/throttled.ts), no fault of the passkey. The client of
 *   the library sends its own requests, so the wait of `Retry-After` is not known here.
 * - `failed`: anything else, with the server's message where the application wrote it (lib/server-words.ts).
 */
export type PasskeyProblemCode =
    | 'rp_mismatch'
    | 'cancelled'
    | 'exists'
    | 'unsupported'
    | 'throttled'
    | 'failed';

export type PasskeyProblem = { code: PasskeyProblemCode; message: string };

type Translate = (key: string, params?: Record<string, string>) => string;

function isSecurityError(error: unknown): boolean {
    if (error instanceof InvalidDomainError) {
        return true;
    }
    const cause =
        error instanceof Error
            ? (error as { cause?: unknown }).cause
            : undefined;
    const named = (e: unknown) =>
        typeof e === 'object' &&
        e !== null &&
        (e as { name?: unknown }).name === 'SecurityError';

    return named(error) || named(cause);
}

export function explainPasskeyError(
    error: unknown,
    rpId: string,
    translate: Translate = t,
): PasskeyProblem {
    if (isSecurityError(error)) {
        return {
            code: 'rp_mismatch',
            message: translate('passkeys.rp_mismatch', { rp_id: rpId }),
        };
    }
    if (
        error instanceof UserCancelledError ||
        (error as { name?: string } | null)?.name === 'NotAllowedError'
    ) {
        return { code: 'cancelled', message: translate('passkeys.cancelled') };
    }
    if (error instanceof PasskeyExistsError) {
        return { code: 'exists', message: translate('passkeys.exists') };
    }
    if (error instanceof NotSupportedError) {
        return {
            code: 'unsupported',
            message: translate('passkeys.unsupported'),
        };
    }
    if (error instanceof ServerError && isThrottled(error.status)) {
        return { code: 'throttled', message: throttledText() };
    }
    if (error instanceof ServerError) {
        return {
            code: 'failed',
            message:
                serverWords(error.status, error.message, translate) ||
                translate('passkeys.invalid'),
        };
    }

    return { code: 'failed', message: translate('passkeys.invalid') };
}

/** Does this page's host belong to the relying party (the host itself or a subdomain)? */
export function hostMatches(
    rpId: string,
    host: string = globalThis.location?.hostname ?? '',
): boolean {
    const want = rpId.toLowerCase();
    const have = host.toLowerCase();

    return have === want || have.endsWith('.' + want);
}
