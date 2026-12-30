<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Validation;

use Illuminate\Validation\Validator;

/**
 * A field that is not of the type its rules ask for gets no further rule.
 *
 * The framework runs every rule of a field, also the ones after a failed
 * `string`: a closure or a rule class that reads the value as text then meets
 * a list and ends in a server error instead of the 422 the failed type rule
 * already stands for. One place for all of the application's validations.
 */
final class TypeStrictValidator extends Validator
{
    private const TYPE_RULES = ['Array', 'Boolean', 'Integer', 'Numeric', 'String'];

    protected function shouldStopValidating($attribute)
    {
        $failed = $this->failedRules[$this->replacePlaceholderInString($attribute)] ?? [];

        return array_intersect_key($failed, array_flip(self::TYPE_RULES)) !== []
            || parent::shouldStopValidating($attribute);
    }
}
