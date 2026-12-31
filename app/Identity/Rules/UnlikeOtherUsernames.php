<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Rules;

use App\Identity\Usernames;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A new username that can be taken for an existing one is refused with the
 * words of a taken name, so the answer says no more about other accounts
 * than `unique` does. The equal name is left to that rule.
 */
final class UnlikeOtherUsernames implements ValidationRule
{
    public function __construct(private readonly ?int $except = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $others = app(Usernames::class)->all($this->except);
        if (! in_array($value, $others, true) && app(Usernames::class)->looksTaken($value, $this->except)) {
            $fail('validation.unique')->translate();
        }
    }
}
