<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class ConnectMailSecretRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'method' => ['required', Rule::in(['token', 'password'])],
            'jmap_username' => ['nullable', 'required_if:method,password', 'string', 'max:255'],
            'secret' => ['required', 'string', 'max:4096'],
            'discovery' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['jmap_username.required_if' => (string) __('mail_settings.secret.username_required')];
    }
}
