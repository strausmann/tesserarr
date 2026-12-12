<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use RuntimeException;
use Throwable;

/**
 * Linking or unlinking a sign-in method was refused. The reason is a fixed
 * word for the log and for the message the person sees; it never names
 * another account.
 */
final class LinkRefused extends RuntimeException
{
    /** No usable proof, intent or target: the confirmation is missing, used, expired or for another change. */
    public const NO_INTENT = 'no_intent';

    /** The callback came from another account, session, method or provider than the intent names. */
    public const MISMATCH = 'mismatch';

    /** The method or provider is not switched on. */
    public const UNAVAILABLE = 'unavailable';

    /** The subject at this provider is bound to an account already (never says to which). */
    public const TAKEN = 'taken';

    /** The account has an identity at this provider already. */
    public const PROVIDER_TAKEN = 'provider_taken';

    /** The identity is not the account's own. */
    public const NOT_OWN = 'not_own';

    /** The person did not approve at the provider (Plex). */
    public const NOT_APPROVED = 'not_approved';

    /** The provider's answer was unusable (state, token, transport). */
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Linking a sign-in method was refused: '.$reason, 0, $previous);
    }

    /** The sentence the person sees. */
    public function shown(): string
    {
        return __('identities.refused.'.$this->reason);
    }
}
