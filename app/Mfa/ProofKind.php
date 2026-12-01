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
}
