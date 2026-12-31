<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Concurrency;

/**
 * A named point in a critical section where a test can hold several
 * processes and release them at once, to force a race that would otherwise
 * be a matter of luck.
 *
 * Production binds NullConcurrencyBarrier, which does nothing.
 */
interface ConcurrencyBarrier
{
    /**
     * The closed list of barrier points. A new point is a plan change, not
     * something a task adds on the side.
     */
    public const POINTS = [
        'invitation.consume',
        'invitation.reserve',
        'operators.check',
        'email.claim',
        'identity.create',
        'login-methods.check',
        // Task 16, fix round 1: two accounts bind the same (provider, subject): after the lookup, before the insert.
        'identity.link',
        // Task 11, security review round 1: parallel password attempts on one account.
        'sign-in.count',
        // Task 18: two requests of one satellite claim a job at the same moment (start of the claim transaction).
        'satellite.claim',
        // Task 22b: two requests create a share on the same real path (the manual form and the import from Plex): after the changes, before the check under the lock `media_shares.root`.
        'media-share.root-check',
        // Issue #284: two removals of accounts start at the same moment (reached by the race scenario, before the call).
        'account.remove',
        // ADR-0030: a sign-in after a redemption, another change of the account in between (reached by the race scenario).
        'session.epoch',
        // ADR-0030: an invitation is written, not committed (reached by InvitationService::issue).
        'invitation.issue',
        // ADR-0030: an account is taken back, the redemption not committed (reached by InvitationService).
        'recovery.taken',
        // ADR-0037: the holder accepts or rejects the noted way; the account is locked, nothing is committed.
        'recovery.switching',
        'recovery.rejecting',
        // ADR-0037: a signed-in request has read its session and passed the sign-out check, the answer is not made.
        'mfa.door',
        // ADR-0030: the accounts of a grant are locked, the grant not written yet (reached by BulkGrantAction).
        'grants.locked',
        // ADR-0035: a Plex redemption holds the shared lock of the sign-in method and has checked the switch, not committed.
        'method.entered',
        // ADR-0037: a door has checked its way, the gate has not read the account yet.
        'sign-in.enter',
        // ADR-0037: the gate holds the row of the account, the session is not made yet.
        'sign-in.locked',
        // ADR-0037: a new username was checked against the look-alikes under its lock, the account is not written yet.
        'username.checked',
    ];

    public function reached(string $point): void;
}
