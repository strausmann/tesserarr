<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\Actor;
use App\Invitations\OpenLinks;
use App\Mfa\SignInEpoch;
use App\Models\User;

/**
 * What a lock ends besides the lock itself (ADR-0030), for the web interface
 * and the console alike: every session and "remember me" of the account, and
 * every open invitation link it issued or that opens it. Unlocking brings
 * none of it back. API accesses stay: a locked account's are refused, and
 * they work again after unlock.
 *
 * Both methods run inside the transaction of the lock: hold() before the
 * accounts are locked (lock order of ADR-0025), contain() after the change.
 * Live connections are closed by the caller after the commit.
 */
final class AccountContainment
{
    public const REASON = 'account_locked';

    public function __construct(private readonly OpenLinks $links) {}

    public function hold(User $account): void
    {
        $this->links->hold($this->links->endedByLock((int) $account->getKey()));
    }

    /** @return int how many links were revoked */
    public function contain(User $account, Actor $by): int
    {
        SignInEpoch::raise($account);

        return $this->links->revoke($this->links->endedByLock((int) $account->getKey()), $by, self::REASON);
    }
}
