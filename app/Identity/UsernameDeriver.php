<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Rules\Username;

/**
 * Proposes a free username from what a sign-in provider sends, for example
 * the `preferred_username` of OIDC. Providers often send an e-mail-shaped
 * value (Entra ID sends the UPN): only the part before the first "@" is used,
 * so a username never looks like an address (Spec 16.16, Go audit #6/#7).
 *
 * The result is brought into the username form (lower case, NFC, allowed
 * characters only), padded to the minimum length and numbered when taken:
 * "bob", "bob2", "bob3" ... No name comes out that the username rule would
 * refuse when typed: the fallback name is taken then.
 */
final class UsernameDeriver
{
    private const FALLBACK = 'user';

    /** Characters of what a provider sends that are looked at: far more than a username keeps. */
    private const LOOKED_AT = 512;

    public function __construct(private readonly Usernames $usernames) {}

    public function derive(string $preferred): string
    {
        $base = $this->base($preferred);
        $taken = $this->usernames->all();
        $exact = array_flip($taken);
        $candidate = $base;
        // Numbered on while the name is used, or could be taken for one that is.
        for ($n = 2; isset($exact[$candidate]) || NameForm::lookAlikeOf($candidate, $taken, ignoreAccents: true) !== null; $n++) {
            $candidate = $base.$n;
            // The number is part of the name: it is held against the rule too.
            if (! Username::accepts($candidate)) {
                $base = self::FALLBACK;
                $candidate = $base.$n;
            }
        }

        return $candidate;
    }

    /** The name before it is numbered: what the provider sends in the username form, or the fallback. */
    public function base(string $preferred): string
    {
        $local = mb_substr(trim(explode('@', $preferred, 2)[0]), 0, self::LOOKED_AT);
        $base = (string) preg_replace('/[^\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}._-]+/u', '', NameForm::withoutInvisible(Username::normalise($local)));
        $base = NameForm::withoutForeignMarks($base);
        // What was taken out can have stood between a letter and its mark: composed again, or no sign-in finds it.
        $base = trim(DoNotEmit::preferred(Username::normalise($base)), '.-_');

        if ($base === '') {
            $base = self::FALLBACK;
        } elseif (mb_strlen($base) < Username::MIN) {
            $base .= '-'.self::FALLBACK;
        }

        $base = mb_substr($base, 0, Username::MAX - 6);

        return Username::accepts($base) ? $base : self::FALLBACK;
    }
}
