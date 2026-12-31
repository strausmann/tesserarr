<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The account address of one account as a page shows it (My account, the
 * user detail page): the confirmed address, the one waiting for its link and
 * until when, and whether an address can be entered now (and if not, why).
 * Only for whom may see the address: the account itself, or `users.view`. Why
 * the link did not go out says something about the account's key, so it is only
 * for the account itself and for whom may act on it ($why).
 */
final readonly class AccountEmailState
{
    /**
     * @return array{confirmed: string|null, pending: string|null, pending_until: string|null, undelivered: string|null, entry: array{allowed: bool, reason: string|null}}
     */
    public static function of(User $user, AccountEmailPolicy $policy, bool $why): array
    {
        $until = $user->pending_email_reserved_until;
        $held = $until !== null && $until->isFuture() ? $until : null;
        $pending = $held === null ? null : $user->pending_email;
        $pendingUntil = $held === null || $pending === null ? null : $held->toIso8601String();
        $reason = $policy->refusal();
        $undelivered = $pending === null || ! $why ? null : DB::table('email_confirmations')->where('user_id', $user->id)->whereNull('used_at')->orderByDesc('id')->value('undelivered');

        return [
            'confirmed' => $user->confirmedEmail(),
            'pending' => $pending,
            'pending_until' => $pendingUntil,
            'undelivered' => is_string($undelivered) ? self::category($undelivered) : null,
            'entry' => ['allowed' => $reason === null, 'reason' => $reason],
        ];
    }

    /** The reason word of the mail as one of the sentences the page has. */
    private static function category(string $reason): string
    {
        return match (true) {
            $reason === 'key_check' => 'check',
            str_starts_with($reason, 'key_') => 'key',
            $reason === 'withhold' || $reason === 'held' => 'no_key',
            // The mail may have gone out (ADR-0033): nothing here says that it did not.
            in_array($reason, ['submission_unknown', 'draft_not_removed', 'smtp_timeout', 'smtp_answer_too_large', 'max_attempts'], true) => 'unknown',
            default => 'delivery',
        };
    }
}
