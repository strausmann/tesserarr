<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Account;

use App\Mail\RecipientKey;
use Illuminate\Foundation\Http\FormRequest;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class UpdatePgpKeyRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['pgp_public_key' => ['required', 'string', 'max:'.RecipientKey::MAX_BYTES]];
    }
}
