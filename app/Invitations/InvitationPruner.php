<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes invitations that ended RETENTION_DAYS ago: expired, revoked or redeemed. What happened to them stays in the
 * audit log.
 *
 * Two kinds of rows stay:
 * - the invitation an existing account came from (redeemed_by_user_id, not a recovery link; the account page shows
 *   when it was invited);
 * - the newest access invitation that was not revoked, which the setup checklist reads as "somebody was invited".
 *
 * A restore does not need the rows: it revokes every invitation of the backup that is still open, whatever the
 * database in use holds (App\Database\Restore\EndAccess).
 */
final class InvitationPruner
{
    public const RETENTION_DAYS = 90;

    /** @return int how many rows were deleted */
    public function prune(): int
    {
        $before = now()->subDays(self::RETENTION_DAYS);
        $invited = DB::table('invitations')->where('kind', InvitationKind::Access->value)->whereNull('revoked_at')->max('id');

        return DB::table('invitations')
            ->where(fn (Builder $rows) => $rows->whereNull('redeemed_by_user_id')->orWhere('kind', InvitationKind::Recovery->value))
            ->when($invited !== null, fn (Builder $rows) => $rows->where('id', '!=', $invited))
            // The end of an invitation: the redemption or the revocation, else the expiry.
            ->whereRaw('coalesce(redeemed_at, revoked_at, expires_at) < ?', [$before])
            ->delete();
    }
}
