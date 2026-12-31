<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class SaveSmtpRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'host' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z0-9_.\-:\[\]]+\z/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(['tls', 'starttls', 'auto'])],
            // Not `username`: that name is flashed after a failed validation
            // (the sign-in forms show it again), and this one may be an address.
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'from_address' => ['required', 'string', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
