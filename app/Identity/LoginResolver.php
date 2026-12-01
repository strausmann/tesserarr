<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Rules\Username;
use App\Models\User;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailNormalizer;
use App\Privacy\PiiKeys;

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
     * The part of a throttle key that names the sign-in (Go audit #5.1,
     * Sichtprüfung R1, security review of task 11):
     *
     * - when an account matches, the account itself: an HMAC of its id. Its
     *   username and its confirmed address (in any spelling) then count
     *   against one limit, so the two names of an account do not double the
     *   attempts;
     * - otherwise an HMAC of the normalised input (an address as BlindIndex
     *   normalises it: NFC, lower case, IDN; a username as Username does).
     *
     * Never the name, the address or the id itself: with the database cache
     * store the key is stored in cache.key. The lookup runs for every
     * attempt, matched or not, and changes nothing in the answer: the
     * response, the status and the timebox are the same either way.
     */
    public static function throttleKey(string $login): string
    {
        $key = app(PiiKeys::class)->blindIndex;
        $user = app(self::class)->resolve($login);
        if ($user !== null) {
            return 'account:'.hash_hmac('sha256', 'user|'.$user->getKey(), $key);
        }

        $login = trim($login);
        $normal = str_contains($login, '@') ? EmailNormalizer::normalize($login) : 'username|'.Username::normalise($login);

        return 'name:'.hash_hmac('sha256', $normal, $key);
    }
}
