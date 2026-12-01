<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Rules\Username;
use App\Models\User;
use App\Privacy\BlindIndex;
use App\Privacy\EmailConfirmation;

/**
 * Finds the account a sign-in name means (task 11, Spec 16.16): with an "@"
 * a confirmed account address, found by its blind index; otherwise the
 * username in its stored form (lower case, NFC). A reserved, unconfirmed
 * address finds nobody: it only counts once its owner opened the link.
 *
 * Locked accounts are found too: the caller decides, after the one password
 * check every attempt makes (FortifyServiceProvider).
 */
final class LoginResolver
{
    public function __construct(private readonly EmailConfirmation $emails) {}

    public function resolve(string $login): ?User
    {
        $login = trim($login);
        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            return $this->emails->confirmedOwnerOf($login);
        }

        return User::query()->where('username', Username::normalise($login))->first();
    }

    /**
     * The part of a throttle key that names the sign-in: an HMAC with the
     * blind index key, never the name itself. With CACHE_STORE=database the
     * key is stored in cache.key; a plain name or address there would be
     * personal data in clear text (Sichtprüfung R1).
     */
    public static function throttleKey(string $login): string
    {
        $login = trim($login);
        $normal = str_contains($login, '@') ? $login : Username::normalise($login);

        return BlindIndex::of($normal);
    }
}
