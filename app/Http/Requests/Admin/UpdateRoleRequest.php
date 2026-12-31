<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Authorization\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class UpdateRoleRequest extends FormRequest
{
    /**
     * The permissions of a role, for a new one and a change.
     *
     * @return array<string, list<mixed>>
     */
    public static function permissionRules(): array
    {
        return [
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(Permission::values(Permission::assignableToUsers()))],
        ];
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::permissionRules();
    }
}
