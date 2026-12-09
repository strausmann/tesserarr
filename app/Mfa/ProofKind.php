<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

/**
 * How a ConfirmationProof was earned: a passkey assertion with user
 * verification, a TOTP code, or, for an account that has no second factor
 * yet and only to set up the first one, the password.
 */
enum ProofKind: string
{
    case Passkey = 'passkey';
    case Totp = 'totp';
    case PasswordBootstrap = 'password_bootstrap';
    /**
     * Operator ruling 02.12.2026 (Spec 9.3): for an account without a password
     * and without a second factor, a fresh upstream sign-in of this session
     * (OIDC, Plex, header) counts once, only to set up the first second
     * factor. Defined here so proofs and policy have room for it; nothing
     * issues it before task 13 (ConfirmationProofs::kindsFor).
     */
    case UpstreamBootstrap = 'upstream_bootstrap';

    /** A passkey assertion or a TOTP code: a second factor of the account itself, not a bootstrap. */
    public function isSecondFactor(): bool
    {
        return $this === self::Passkey || $this === self::Totp;
    }
}
