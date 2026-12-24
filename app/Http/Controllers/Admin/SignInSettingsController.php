<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Mfa\MfaPolicy;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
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
        private readonly AccountEmailPolicy $emailPolicy,
        private readonly SettingsRegistry $registry,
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
            // P14: "Konten und Einladungen". The switch is the setting itself; `refusal` says what else keeps an
            // address from being entered (no mail transport, a mail account that needs a new sign-in), so the
            // switch is never read as "addresses work now". The invitation period has its place in the general
            // settings; it is only shown here.
            'accounts' => [
                'email_allowed' => $this->settings->get(AccountEmailPolicy::SETTING, false) === true,
                'email_refusal' => $this->emailPolicy->refusal(),
                'invitation_days' => (int) $this->registry->value(SettingKey::InvitationDays),
            ],
        ]);
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $valid = $request->validate([
            'mfa_everybody' => ['required', 'boolean'],
            // Optional: a client that only knows the second factor keeps working and changes nothing else.
            'email_allowed' => ['sometimes', 'boolean'],
        ]);
        $everybody = (bool) $valid['mfa_everybody'];
        if ($everybody !== $this->policy->requiredForEverybody()) {
            $this->settings->set(MfaPolicy::SETTING, $everybody, Actor::user($user));
        }
        if (array_key_exists('email_allowed', $valid)) {
            $allowed = (bool) $valid['email_allowed'];
            if ($allowed !== ($this->settings->get(AccountEmailPolicy::SETTING, false) === true)) {
                $this->settings->set(AccountEmailPolicy::SETTING, $allowed, Actor::user($user));
            }
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('signin_settings.saved')]);

        return back();
    }
}
