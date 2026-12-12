<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use RuntimeException;

/**
 * The invitation cannot be redeemed. One message for every reason (unknown,
 * used, revoked, expired, reserved by another redemption, an invitation its
 * issuer may no longer give, a recovery invitation for a locked account): the reason is in
 * the audit log only, so the answer tells nobody which tokens exist.
 */
final class InvitationNotRedeemable extends RuntimeException
{
    public const UNKNOWN = 'unknown';

    public const REDEEMED = 'redeemed';

    public const REVOKED = 'revoked';

    public const EXPIRED = 'expired';

    public const RESERVED = 'reserved';

    public const IDENTITY_TAKEN = 'identity_taken';

    /** An invitation whose issuer may no longer give it (InvitationService::recoveryTarget, assertAccessIssuerStillMay). */
    public const ISSUER_LACKS_PERMISSION = 'issuer_lacks_permission';

    /** A recovery invitation for an account that is locked now. */
    public const TARGET_LOCKED = 'target_locked';

    /** Reserved InvitationStore::MAX_RESERVATIONS times already (task 11). */
    public const RESERVATIONS_EXHAUSTED = 'reservations_exhausted';

    /** A setup code while an operator exists (task 11): the first run is over. */
    public const SETUP_CLOSED = 'setup_closed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('invitation_not_redeemable');
    }
}
