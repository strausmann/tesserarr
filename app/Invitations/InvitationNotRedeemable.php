<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use RuntimeException;
use Throwable;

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

    /**
     * A recovery of an account that has a second factor, through a way that does not prove it, without the
     * acknowledgement that it will be asked for (ADR-0029).
     */
    public const FACTOR_UNACKNOWLEDGED = 'factor_unacknowledged';

    /**
     * The identity waits for the account's own second factor (bound by auto-link) and the account has none:
     * it could not be signed in, so nothing is used up.
     */
    public const OWN_FACTOR_MISSING = 'own_factor_missing';

    /** The sign-in method was switched off while the redemption ran. */
    public const METHOD_OFF = 'method_off';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('invitation_not_redeemable');
    }

    /**
     * What the redeem page says when a provider's sign-in could not redeem. A missing tick is the person's
     * own to set and the link still works, so it is not reported as unusable.
     */
    public static function pageMessage(?Throwable $refusal): string
    {
        return __(match ($refusal instanceof self ? $refusal->reason : null) {
            self::FACTOR_UNACKNOWLEDGED => 'invitations.redeem.second_factor_reopen',
            self::OWN_FACTOR_MISSING => 'invitations.redeem.other_way',
            default => 'invitations.redeem.not_redeemable',
        });
    }
}
