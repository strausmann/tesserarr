<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Rules;

use App\Identity\NameForm;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The name an account is shown with: up to 255 characters, no control
 * characters or bidi overrides and nothing invisible that its writing does
 * not need (NameForm::hasHidden: emoji sequences and joiners stay).
 * Empty means "show the username".
 */
final class DisplayName implements ValidationRule
{
    public const MAX = 255;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // The length first: nothing longer than a name is looked at character by character.
        if (is_string($value) && mb_strlen($value) > self::MAX) {
            $fail('validation.display_name.length')->translate(['max' => self::MAX]);

            return;
        }
        if (! is_string($value) || NameForm::hasHidden($value)) {
            $fail('validation.display_name.format')->translate();
        }
    }
}
