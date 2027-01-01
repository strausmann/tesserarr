<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Rules;

use App\Identity\DoNotEmit;
use App\Identity\NameForm;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Normalizer;

/**
 * A username: 3 to 64 characters, lower case, in Unicode NFC, made of
 * letters, digits, dot, underscore and dash, and nothing invisible (NameForm:
 * some fillers count as letters). A combining mark, spacing or not (the vowel
 * signs of Bengali or Tamil), only on a letter of its own writing, and no
 * sequence Unicode says not to write (DoNotEmit). Never an "@": a username must
 * never look like an e-mail address, or the sign-in name "username or
 * e-mail" would be ambiguous (Spec 16.16).
 *
 * The rule checks the stored form. Input is brought into it first with
 * Username::normalise() (lower case, NFC, trimmed), so "Max" and "max" are
 * the same name.
 *
 * Applies wherever a username comes in: redeeming an invitation (task 10),
 * renaming, the command line and the API.
 */
final class Username implements ValidationRule
{
    public const MIN = 3;

    public const MAX = 64;

    private const PATTERN = '/\A[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}._-]+\z/u';

    public static function normalise(string $value): string
    {
        $value = trim($value);
        // Far longer than a username: refused by its length, not worth what NFC costs on it.
        if (strlen($value) > NameForm::LONGEST_NORMALISED) {
            return mb_strtolower($value);
        }
        $nfc = Normalizer::normalize($value, Normalizer::FORM_C);

        return mb_strtolower($nfc === false ? $value : $nfc);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = is_string($value) ? self::refusal($value) : 'validation.username.format';
        if ($key !== null) {
            $fail($key)->translate(['min' => self::MIN, 'max' => self::MAX]);
        }
    }

    /** Would the rule take $value from somebody who typed it? For a name this instance makes itself. */
    public static function accepts(string $value): bool
    {
        return self::refusal($value) === null;
    }

    /** The line that says why $value is no username, or null. */
    private static function refusal(string $value): ?string
    {
        if (str_contains($value, '@')) {
            return 'validation.username.at_sign';
        }

        $length = mb_strlen($value);
        if ($length < self::MIN || $length > self::MAX) {
            return 'validation.username.length';
        }

        $formed = Normalizer::normalize($value, Normalizer::FORM_C) === $value
            && mb_strtolower($value) === $value
            && preg_match(self::PATTERN, $value) === 1
            && ! NameForm::hasInvisible($value)
            && ! NameForm::hasForeignMark($value)
            && ! DoNotEmit::in($value);

        return $formed ? null : 'validation.username.format';
    }
}
