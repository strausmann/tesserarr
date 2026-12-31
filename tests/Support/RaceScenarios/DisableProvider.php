<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Admin\OidcProviderController;
use App\Identity\Oidc\OidcProvider;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * An operator (the first argument) switches the OIDC provider of the second argument off through
 * OidcProviderController::update, what the route calls. The change is made, then the process stops at the barrier point
 * `login-methods.check` before it takes the exclusive lock of the guard and reads the accounts. Reports whether the
 * switch was applied or refused, and for how many.
 */
final class DisableProvider implements RaceScenario
{
    public function __construct(private readonly OidcProviderController $controller) {}

    public function run(array $arguments): mixed
    {
        $operator = User::query()->where('username', $arguments[0])->firstOrFail();
        Auth::setUser($operator);
        $provider = OidcProvider::query()->findOrFail((int) $arguments[1]);
        $form = [
            ...$provider->only(['slug', 'display_name', 'issuer', 'client_id', 'scopes', 'max_age', 'sort_order', 'auto_link_by_verified_email']),
            'mfa_trust' => $provider->mfa_trust->value,
            'enabled' => false,
        ];
        $request = Request::create('/settings/sign-in/oidc/'.$arguments[1], 'PUT', $form, server: ['HTTP_ACCEPT' => 'application/json']);
        app()->instance('request', $request);
        $response = $this->controller->update($request, (int) $arguments[1], $operator);

        if ($response->getStatusCode() === 422) {
            return ['applied' => false, 'affected' => json_decode((string) $response->getContent(), true)['affected'] ?? null];
        }

        return ['applied' => true];
    }
}
