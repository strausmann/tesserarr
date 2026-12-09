<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Mfa\MfaPolicy;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The sign-in settings (Settings-Auth.dc.html), part "Zweiter Faktor"
 * (task 12, Spec 9.3): the operator's switch "a second factor for
 * everybody", and the rule that cannot be switched off: whoever holds an
 * administrative permission always needs one. Task 13 adds the OIDC
 * providers (listed here, changed by OidcProviderController); the other
 * sign-in methods and their trust settings join with tasks 14 to 16. A change is
 * logged by the settings store (`setting.update`).
 */
final class SignInSettingsController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly MfaPolicy $policy,
    ) {}

    public function edit(): Response
    {
        return Inertia::render('admin/settings/SignIn', [
            'mfa' => ['everybody' => $this->policy->requiredForEverybody()],
            // Task 13: the OIDC providers (OidcProviderController changes them).
            'oidc' => OidcProviderController::listing(),
            // Task 14: the Plex sign-in (PlexSettingsController changes it).
            'plex' => PlexSettingsController::state(),
            // Task 15: the header sign-in (HeaderSettingsController changes it).
            'header' => HeaderSettingsController::state(),
        ]);
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $valid = $request->validate(['mfa_everybody' => ['required', 'boolean']]);
        $everybody = (bool) $valid['mfa_everybody'];
        if ($everybody !== $this->policy->requiredForEverybody()) {
            $this->settings->set(MfaPolicy::SETTING, $everybody, Actor::user($user));
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('signin_settings.saved')]);

        return back();
    }
}
