<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Mfa\MfaEvidence;
use App\Models\User;

/**
 * The account an OIDC sign-in signs in, and how: $autoLinked when this
 * sign-in bound the identity through the confirmed address, the
 * `auth_time` of the ID token (UpstreamBootstrap), what `amr` proved, and
 * the identity whose account must still prove its own second factor.
 */
final readonly class OidcSignInResult
{
    public function __construct(
        public User $user,
        public bool $autoLinked,
        public ?int $authTime,
        public MfaEvidence $evidence = MfaEvidence::NotProven,
        // An auto-linked identity whose account has not proven its own second
        // factor since: this session must, whatever the trust setting.
        public ?int $pendingIdentityId = null,
        // The identity that signed in (ADR-0037).
        public ?int $identityId = null,
    ) {}
}
