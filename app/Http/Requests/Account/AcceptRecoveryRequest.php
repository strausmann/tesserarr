<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Account;

use App\Identity\DisabledSignIns;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "That was me" counts only from a session that signed in with the noted way (ADR-0037). Checked before the
 * confirmation is used up (RequireConfirmation), so a refusal costs nothing.
 */
final class AcceptRecoveryRequest extends FormRequest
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
            if ($user instanceof User && $disabled->pending($user) !== null
                && ! $disabled->signedInWithNoted($user, SessionAuthContext::of($this->session(), $user))) {
                $validator->errors()->add('recovery', __('account.recovery.accept_other_way'));
            }
        }];
    }
}
