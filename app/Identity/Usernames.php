<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Rules\Username;
use App\Models\User;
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
     * The account that what was typed means, or null. A name stored before Username::normalise() wrote sequences
     * over keeps its form: the name exactly as typed goes first, the written one second, so neither of two such
     * accounts is taken for the other. One query, whatever is found.
     */
    public static function accountNamed(string $typed): ?User
    {
        $forms = array_unique([Username::asTyped($typed), Username::normalise($typed)]);
        // No name is anything but UTF-8, and the database takes nothing else.
        $forms = array_values(array_filter($forms, fn (string $form): bool => mb_check_encoding($form, 'UTF-8')));
        if ($forms === []) {
            return null;
        }
        $found = User::query()->whereIn('username', $forms)->get();

        return $found->firstWhere('username', $forms[0]) ?? $found->first();
    }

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
