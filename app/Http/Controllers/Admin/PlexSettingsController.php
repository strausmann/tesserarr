<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The Plex sign-in of the sign-in settings (task 14, Settings-Auth.dc.html,
 * part "Plex"): the switch and how far the second factor of the method
 * counts. Needs `login_methods.manage` (route `can:`).
 *
 * - Plex sends no `amr`: only "ask for the own factor" (the default) and
 *   "trust the upstream sign-in" are offered (UpstreamMfaTrust::availableFor,
 *   until trial V3 has measured what Plex can say).
 * - Switching Plex on, and any change of the trust, needs a fresh second
 *   factor (SecurityAction::PlexSignIn): both decide who can enter and what
 *   they still have to prove. Switching it off does not: it only narrows.
 * - Each stored setting is logged by the settings store (`setting.update`)
 *   with its key and, for the switch, its new state.
 */
final class PlexSettingsController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ConfirmationProofs $proofs,
    ) {}

    /** @return array{enabled: bool, mfa_trust: string, options: list<string>} */
    public static function state(): array
    {
        $methods = app(LoginMethodSettings::class);

        return [
            'enabled' => $methods->enabled(LoginMethod::Plex),
            'mfa_trust' => $methods->mfaTrust(LoginMethod::Plex)->value,
            'options' => array_map(fn (UpstreamMfaTrust $t) => $t->value, UpstreamMfaTrust::availableFor(LoginMethod::Plex)),
        ];
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $options = self::state()['options'];
        $valid = $request->validate([
            'enabled' => ['required', 'boolean'],
            'mfa_trust' => ['required', 'string', Rule::in($options)],
        ]);
        $enabled = (bool) $valid['enabled'];
        $trust = (string) $valid['mfa_trust'];
        $before = self::state();

        $enabling = $enabled && ! $before['enabled'];
        $loosening = $trust !== $before['mfa_trust'];
        if (($enabling || $loosening) && $this->proofs->consume($request->session(), $user, SecurityAction::PlexSignIn) === null) {
            return back()->withErrors(['confirmation' => __('confirmation.required')]);
        }

        $actor = Actor::user($user);
        if ($enabled !== $before['enabled']) {
            $this->settings->set(LoginMethodSettings::key(LoginMethod::Plex), $enabled, $actor);
        }
        if ($loosening) {
            $this->settings->set('login.plex.mfa_trust', $trust, $actor);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('plex.saved')]);

        return back();
    }
}
