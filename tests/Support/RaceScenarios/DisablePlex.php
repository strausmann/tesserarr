<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Admin\PlexSettingsController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * An operator (the first argument) switches Plex off through PlexSettingsController::update, what the route calls. The
 * change is made, then the process stops at the barrier point `login-methods.check` before it takes the exclusive
 * lock of the guard and reads the accounts. Reports whether the switch was applied or refused, and for how many.
 */
final class DisablePlex implements RaceScenario
{
    public function __construct(private readonly PlexSettingsController $controller) {}

    public function run(array $arguments): mixed
    {
        $operator = User::query()->where('username', $arguments[0])->firstOrFail();
        // Signed in, as behind the route: the controller then locks the operator's row (ADR-0035).
        Auth::setUser($operator);
        $request = Request::create('/settings/sign-in/plex', 'PUT', ['enabled' => false, 'mfa_trust' => 'require_own'], server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $this->controller->update($request, $operator);

        if ($response->getStatusCode() === 422) {
            return ['applied' => false, 'affected' => json_decode((string) $response->getContent(), true)['affected'] ?? null];
        }

        return ['applied' => true];
    }
}
