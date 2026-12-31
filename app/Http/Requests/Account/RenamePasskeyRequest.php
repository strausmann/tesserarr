<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;
use Laravel\Passkeys\Passkey;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class RenamePasskeyRequest extends FormRequest
{
    /** Somebody else's passkey answers like one that is not there, before anything is said about the form. */
    public function authorize(): bool
    {
        $passkey = $this->route('passkey');
        abort_unless($passkey instanceof Passkey && (int) $passkey->user_id === (int) $this->user()?->getAuthIdentifier(), 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:100', 'not_regex:/\p{C}/u']];
    }
}
