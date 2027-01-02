<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Authorization\Permission;
use App\Authorization\TokenPreset;
use App\Http\Controllers\Api\App\TokenController;
use App\Tokens\TokenIssuer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class IssueTokenRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.TokenIssuer::NAME_MAX],
            'preset' => ['nullable', 'string', Rule::enum(TokenPreset::class)],
            'permissions' => ['required_without:preset', 'array', 'max:'.count(Permission::cases())],
            'permissions.*' => ['string', Rule::enum(Permission::class)],
            'expires' => ['required', 'string', Rule::in(TokenController::EXPIRY_CHOICES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        // "required when preset is missing" means nothing to somebody who ticks permissions.
        return ['permissions.required_without' => (string) __('tokens.choose_permission')];
    }
}
