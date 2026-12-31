<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use RuntimeException;
use Throwable;

/**
 * An OIDC sign-in that did not come through: the reason is a fixed word for
 * the log and the tests; the person sees one message for every reason
 * (oidc.failed) except a missing account (oidc.no_account).
 */
final class OidcSignInFailed extends RuntimeException
{
    public const STATE = 'state';

    public const PROVIDER_ERROR = 'provider_error';

    public const DISCOVERY = 'discovery';

    public const TOKEN = 'token';

    public const NO_ACCOUNT = 'no_account';

    public const DISABLED = 'way_disabled';

    public const LOCKED = 'locked';

    /** A lock, a reset or a new password came between the check and the session (SignInGate). */
    public const CHANGED = 'account_changed';

    public const CONFLICT = 'conflict';

    public const INVITATION = 'invitation';

    public const PROVIDER_CHANGED = 'provider_changed';

    /** An auto-linked identity whose account no longer has the own factor it was bound under (task review I1). */
    public const OWN_FACTOR_MISSING = 'own_factor_missing';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('The OIDC sign-in failed: '.$reason.'.', 0, $previous);
    }
}
