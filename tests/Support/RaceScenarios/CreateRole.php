<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Admin\RoleController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The account named in the first argument creates a role with the name in the
 * second and no permission, through RoleController::store. Reports whether the
 * role was created, or the message that refused the name.
 */
final class CreateRole implements RaceScenario
{
    public function __construct(private readonly RoleController $roles) {}

    public function run(array $arguments): mixed
    {
        $actor = User::query()->where('username', $arguments[0])->firstOrFail();
        $request = Request::create('/roles', 'POST', ['name' => $arguments[1], 'permissions' => []]);
        app()->instance('request', $request);

        try {
            app()->call($this->roles->store(...), ['request' => $request, 'actor' => $actor]);
        } catch (ValidationException $refused) {
            return ['created' => false, 'refused' => $refused->errors()['name'][0] ?? null];
        }

        return ['created' => true];
    }
}
