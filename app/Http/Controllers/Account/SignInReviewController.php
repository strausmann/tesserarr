<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Mfa\LiveSession;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/** "I know all of them": the account has looked at what a recovery left in place (ADR-0037). */
#[SelfService]
final class SignInReviewController extends Controller
{
    public function dismiss(#[CurrentUser] User $user, SignInReview $review, AuditLogger $audit): RedirectResponse
    {
        LiveSession::write(function () use ($user, $review, $audit): void {
            $review->dismiss($user);
            $audit->record(AuditAction::SignInReviewed, Actor::user($user), $user);
        });

        return back();
    }
}
