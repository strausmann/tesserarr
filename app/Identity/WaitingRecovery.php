<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Audit\Actor;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * A recovery whose new way still waits for the second factor (ADR-0037).
 * While it waits, whoever holds that way has not shown to be the holder, so
 * the account does not change where it is reached.
 */
final class WaitingRecovery
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The noted way, while the account still has it.
     *
     * @return array{way: string, id: int|null}|null
     */
    public function of(User $user): ?array
    {
        $pending = $user->recovery_pending;
        if ($pending === null) {
            return null;
        }
        $there = match ($pending['way']) {
            DisabledSignIns::PASSWORD => $user->password !== null,
            DisabledSignIns::IDENTITY => $this->db->table('identities')->where('id', $pending['id'])->where('user_id', $user->getKey())->exists(),
            default => false,
        };

        return $there ? $pending : null;
    }

    /**
     * Is this a change by the account itself while it waits? It is refused then: its address and PGP key stay. An
     * operator changing somebody else is not. Asked under the lock of the account, from the row as it is now.
     */
    public function bars(User $account, Actor $by): bool
    {
        if ($by->type !== Actor::USER || $by->id !== (int) $account->getKey()) {
            return false;
        }
        $stored = User::query()->whereKey($account->getKey())->first();

        return $stored !== null && $this->of($stored) !== null;
    }
}
