<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\Actor;
use App\Broadcasting\LiveConnections;
use App\Invitations\OpenLinks;
use App\Mfa\SignInEpoch;
use App\Mfa\TotpSecrets;
use App\Models\User;
use App\Privacy\EmailConfirmation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The one way an account is contained (ADR-0030), so that no caller keeps a
 * list of its own of what has to end:
 *
 * - endSessions(), for a new password and a factor reset: every session and
 *   "remember me", an address still waiting for its confirmation (with its
 *   link), a sign-in method being linked, an authenticator app not confirmed
 *   yet, and the open live connections.
 * - contain(), for a lock and a redeemed recovery link: the same, and every
 *   open invitation link the account issued or that opens it.
 *
 * Unlocking brings none of it back. API accesses are the caller's: a lock
 * keeps them (refused while locked), a recovery revokes them.
 *
 * All methods run inside the transaction of the change: hold() before the
 * accounts are locked (lock order of ADR-0025), the others after it. Live
 * connections close once that transaction has committed.
 */
final class AccountContainment
{
    public const LOCKED = 'account_locked';

    public const RECOVERED = 'account_recovered';

    public const RECOVERY_REJECTED = 'recovery_rejected';

    public function __construct(
        private readonly OpenLinks $links,
        private readonly EmailConfirmation $email,
        private readonly LiveConnections $live,
        private readonly ConnectionInterface $db,
    ) {}

    public function hold(User $account): void
    {
        $this->links->hold($this->links->endedByLock((int) $account->getKey()));
    }

    public function endSessions(User $account, Actor $by): void
    {
        SignInEpoch::raise($account);
        // A secret somebody else may have read is never confirmed later.
        TotpSecrets::dropPending($account);
        // No waiting after it: whoever takes the account back may enter their own address at once.
        $this->email->release($account, $by, block: false);
        $this->db->table('link_intents')->where('user_id', $account->getKey())->whereNull('used_at')->update(['used_at' => now()]);
        $id = (int) $account->getKey();
        DB::afterCommit(fn () => $this->live->close($id));
    }

    /**
     * @param  string  $reason  one of the constants, for the log
     * @return int how many links were revoked
     */
    public function contain(User $account, Actor $by, string $reason = self::LOCKED): int
    {
        $this->endSessions($account, $by);

        return $this->links->revoke($this->links->endedByLock((int) $account->getKey()), $by, $reason);
    }
}
