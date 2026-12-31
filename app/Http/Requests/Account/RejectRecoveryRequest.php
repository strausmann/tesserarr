<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Account;

use App\Identity\DisabledSignIns;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "That was not me" needs something to wait (ADR-0037). Checked before the confirmation is used up
 * (RequireConfirmation).
 */
final class RejectRecoveryRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /** @return list<\Closure> */
    public function after(DisabledSignIns $disabled): array
    {
        return [function (Validator $validator) use ($disabled): void {
            $user = $this->user();
            if (! $user instanceof User || $disabled->pending($user) === null) {
                $validator->errors()->add('recovery', __('account.recovery.nothing_waits'));
            }
        }];
    }
}
