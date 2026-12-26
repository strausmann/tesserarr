<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Http\Controllers\Controller;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Identity\SignInMethodsInUse;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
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
 *   they still have to prove. Switching it off asks for none, but is refused while an account
 *   would be left without a usable way to sign in (ADR-0025).
 * - Each stored setting is logged by the settings store (`setting.update`)
 *   with its key and, for the switch, its new state.
 */
final class PlexSettingsController extends Controller
{
    use RefusesGuardedChanges;

    public function __construct(
        private readonly LoginMethodGuard $guard,
        private readonly AuditLogger $audit,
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

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse|JsonResponse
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
            $set = fn () => $this->settings->set(LoginMethodSettings::key(LoginMethod::Plex), $enabled, $actor);
            if ($enabled) {
                $set();
            } else {
                // Switching off takes the way in from every account that has no other one (ADR-0025, #222).
                try {
                    $this->guard->assertNoneLockedOut(LoginMethod::Plex->value, null, $set);
                } catch (SignInMethodsInUse $inUse) {
                    $this->audit->record(AuditAction::SettingChanged, $actor, null, ['key' => LoginMethodSettings::key(LoginMethod::Plex), 'value' => false, 'affected' => $inUse->affected], AuditOutcome::Denied);

                    return $this->refuse($request, 'login_method_in_use', 422, 'enabled', __('signin_settings.in_use', ['count' => $inUse->affected]), extra: ['affected' => $inUse->affected]);
                }
            }
        }
        if ($loosening) {
            $this->settings->set('login.plex.mfa_trust', $trust, $actor);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('plex.saved')]);

        return back();
    }
}
