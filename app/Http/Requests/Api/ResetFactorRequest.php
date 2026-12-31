<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Mfa\FactorReset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class ResetFactorRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'factor' => ['required', 'string', Rule::in(FactorReset::FACTORS)],
            'passkey' => ['nullable', 'integer', 'required_if:factor,passkey', 'prohibited_unless:factor,passkey'],
            'send_mail' => ['nullable', 'boolean'],
        ];
    }
}
