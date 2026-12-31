<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use RuntimeException;
use Throwable;

/**
 * A Plex sign-in that did not come through: the reason is a fixed word for
 * the log and the tests; the person sees one message for every reason
 * (plex.failed) except a missing account (plex.no_account).
 */
final class PlexSignInFailed extends RuntimeException
{
    /** plex.tv could not be reached, answered with an error or with something unreadable. */
    public const UNAVAILABLE = 'unavailable';

    /** No PIN of this browser, another PIN than the one started, or one past its lifetime. */
    public const PIN = 'pin';

    /** The person did not approve the PIN (or has not yet). */
    public const NOT_APPROVED = 'not_approved';

    /** plex.tv did not accept the token it issued, or the account answer has no usable id. */
    public const ACCOUNT = 'account';

    public const NO_ACCOUNT = 'no_account';

    public const DISABLED = 'way_disabled';

    public const LOCKED = 'locked';

    /** A lock, a reset or a new password came between the check and the session (SignInGate). */
    public const CHANGED = 'account_changed';

    public const INVITATION = 'invitation';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('The Plex sign-in failed: '.$reason.'.', 0, $previous);
    }
}
