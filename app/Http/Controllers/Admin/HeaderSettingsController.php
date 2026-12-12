<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Identity\Header\HeaderAuthConfig;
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
 * The header sign-in of the sign-in settings (task 15, Settings-Auth.dc.html,
 * part "Kopfzeilen-Anmeldung"): the switch and how far the second factor of
 * the method counts. Needs `login_methods.manage` (route `can:`).
 *
 * - What makes the method trustworthy is not here: the shared secret, the
 *   proxy addresses and the header names come from the environment of the
 *   container (HeaderAuthConfig). The page shows them read-only, the secret
 *   only as "set" or "not set".
 * - A header says nothing about a second factor: only "ask for the own factor"
 *   (the default) and "trust the upstream sign-in" are offered, and even
 *   "trust" never covers an account with administrative rights (MfaPolicy).
 * - The method cannot be switched on while no secret is set.
 * - Switching on, and any change of the trust, needs a fresh second factor
 *   (SecurityAction::HeaderSignIn); switching off does not: it only narrows.
 */
final class HeaderSettingsController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ConfirmationProofs $proofs,
    ) {}

    /**
     * @return array{enabled: bool, mfa_trust: string, options: list<string>, configured: bool, portal: string, subject_header: string, name_header: string|null, email_header: string|null, secret_header: string, proxies: list<string>, stable: bool}
     */
    public static function state(): array
    {
        $methods = app(LoginMethodSettings::class);
        $config = HeaderAuthConfig::fromConfig((array) config('tesserarr.header_auth'));

        return [
            'enabled' => $methods->enabled(LoginMethod::Header),
            'mfa_trust' => $methods->mfaTrust(LoginMethod::Header)->value,
            'options' => array_map(fn (UpstreamMfaTrust $t) => $t->value, UpstreamMfaTrust::availableFor(LoginMethod::Header)),
            'configured' => $config->configured(),
            'portal' => $config->preset->label,
            'subject_header' => $config->subjectHeader,
            'name_header' => $config->nameHeader,
            'email_header' => $config->emailHeader,
            'secret_header' => $config->secretHeader,
            'proxies' => $config->proxies,
            'stable' => $config->subjectIsStable(),
        ];
    }

    public function update(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $before = self::state();
        $valid = $request->validate([
            'enabled' => ['required', 'boolean'],
            'mfa_trust' => ['required', 'string', Rule::in($before['options'])],
        ]);
        $enabled = (bool) $valid['enabled'];
        $trust = (string) $valid['mfa_trust'];

        $enabling = $enabled && ! $before['enabled'];
        if ($enabling && ! $before['configured']) {
            return back()->withErrors(['enabled' => __('header.not_configured')]);
        }
        $loosening = $trust !== $before['mfa_trust'];
        if (($enabling || $loosening) && $this->proofs->consume($request->session(), $user, SecurityAction::HeaderSignIn) === null) {
            return back()->withErrors(['confirmation' => __('confirmation.required')]);
        }

        $actor = Actor::user($user);
        if ($enabled !== $before['enabled']) {
            $this->settings->set(LoginMethodSettings::key(LoginMethod::Header), $enabled, $actor);
        }
        if ($loosening) {
            $this->settings->set('login.header.mfa_trust', $trust, $actor);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('header.saved')]);

        return back();
    }
}
