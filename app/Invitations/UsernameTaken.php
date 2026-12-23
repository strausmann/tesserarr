<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use RuntimeException;

/**
 * The username the person chose was taken between the check of the request and the end of the redemption (a second
 * redemption, a rename): the database's unique index refused it (#208).
 *
 * Unlike InvitationNotRedeemable this is the person's to fix, so it is its own exception: nothing was made, the
 * invitation and the person's reservation are untouched, and the controller answers 422 on `username` so another name
 * can be tried. The name itself is not in the message: it is the person's data and the audit log carries none.
 */
final class UsernameTaken extends RuntimeException
{
    /** The reason in the audit entry of the refused step. */
    public const REASON = 'username_taken';

    public function __construct()
    {
        parent::__construct('The chosen username was taken during the redemption.');
    }
}
