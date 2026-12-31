<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Mail\WithoutKeyPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class SaveMailPolicyRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'without_key' => ['required', Rule::enum(WithoutKeyPolicy::class)],
            'allow_private_hosts' => ['required', 'boolean'],
        ];
    }
}
