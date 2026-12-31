<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use Illuminate\Database\ConnectionInterface;

/**
 * Which usernames are still free: not the same as another account's and not
 * to be taken for it (NameForm). Accounts that exist keep their names; only
 * a new name is compared.
 */
final class Usernames
{
    private const LOCK = 'tesserarr:usernames';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Held to the end of the transaction: two names that look alike are not the same to the unique index, so
     * whoever writes one checks and writes under this lock.
     */
    public function lock(): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);
    }

    /**
     * Every username, without the account $except.
     *
     * @return array<int, string>
     */
    public function all(?int $except = null): array
    {
        return $this->db->table('users')
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->orderBy('id')->pluck('username')->map(fn ($name): string => (string) $name)->all();
    }

    /** Can $name (in its stored form) be taken for the name of an account other than $except? */
    public function looksTaken(string $name, ?int $except = null): bool
    {
        return NameForm::lookAlikeOf($name, $this->all($except), ignoreAccents: true) !== null;
    }
}
