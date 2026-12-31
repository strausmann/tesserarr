<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use RuntimeException;
use Throwable;

/**
 * A header sign-in that did not come through: the reason is a fixed word for
 * the log and the tests; the person sees one message for every reason
 * (header.failed) except a missing account (header.no_account). A request that
 * fails a trust check (peer, secret) never gets as far as reading an
 * identity header.
 */
final class HeaderSignInFailed extends RuntimeException
{
    /** The method is on, but no shared secret is set in the environment. */
    public const NOT_CONFIGURED = 'header_not_configured';

    /** The direct peer of the connection is none of TESSERARR_HEADER_AUTH_PROXIES. */
    public const UNTRUSTED_PEER = 'header_untrusted_peer';

    /** The request carries no shared secret header, or an empty one. */
    public const MISSING_SECRET = 'header_missing_secret';

    /** The shared secret header is there, and wrong (or sent more than once). */
    public const BAD_SECRET = 'header_bad_secret';

    /** The subject header is missing. */
    public const MISSING_SUBJECT = 'header_missing_subject';

    /** The subject header is empty, sent more than once, too long or no text. */
    public const BAD_SUBJECT = 'header_bad_subject';

    public const NO_ACCOUNT = 'header_no_account';

    public const DISABLED = 'header_way_disabled';

    public const LOCKED = 'header_locked';

    /** A lock, a reset or a new password came between the check and the session (SignInGate). */
    public const CHANGED = 'header_account_changed';

    public const INVITATION = 'header_invitation';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('The header sign-in failed: '.$reason.'.', 0, $previous);
    }
}
