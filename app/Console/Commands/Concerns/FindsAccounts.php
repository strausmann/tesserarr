<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Console\Support\TerminalText;
use App\Identity\Rules\Username;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * Commands that act on one account find it by username only, never by
 * address (Spec 16.16), and name it as "display name (username) (id N)"
 * with terminal-safe text.
 */
trait FindsAccounts
{
    private function findAccount(string $username): ?User
    {
        $username = Username::normalise($username);
        // Looked up before the rule: an account keeps a name that a new one could not have.
        $user = mb_check_encoding($username, 'UTF-8') ? User::query()->where('username', $username)->first() : null;
        if ($user !== null) {
            return $user;
        }
        $validator = Validator::make(['username' => $username], ['username' => [new Username]]);
        $this->error($validator->fails()
            ? (string) $validator->errors()->first('username')
            : sprintf('No account with the username "%s".', TerminalText::safe($username)));

        return null;
    }

    /** The account of a command that takes `username` or `--id`, one of the two. */
    private function findNamedAccount(mixed $username, mixed $id): ?User
    {
        if (is_string($username) === ($id !== null)) {
            $this->error('Name the account by its username or with --id, not both.');

            return null;
        }

        return is_string($username) ? $this->findAccount($username) : $this->findAccountById(is_string($id) ? $id : '');
    }

    private function findAccountById(string $id): ?User
    {
        // Digits only: anything else is no number of an account.
        $user = preg_match('/\A[0-9]{1,18}\z/', $id) === 1 ? User::query()->find((int) $id) : null;
        if ($user === null) {
            $this->error(sprintf('No account with the number "%s".', TerminalText::safe($id)));
        }

        return $user;
    }

    private function describe(User $user): string
    {
        $name = TerminalText::safe($user->display_name);
        $handle = TerminalText::safe($user->username);

        return $name !== '' && $name !== $handle
            ? sprintf('%s, %s (id %d)', $name, $handle, $user->id)
            : sprintf('%s (id %d)', $handle, $user->id);
    }
}
