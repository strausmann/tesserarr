<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\Concurrency\ConcurrencyBarrier;
use App\Http\Controllers\Account\PgpKeyController;
use App\Http\Controllers\Admin\OidcProviderController;
use App\Http\Requests\Account\UpdatePgpKeyRequest;
use App\Identity\Oidc\OidcProvider;
use App\Mail\MailSetup;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Tests\Support\Mail\TestKeys;

/**
 * Signs in as the account of the first argument, stops at the barrier point
 * `session.epoch` (the request has passed its checks) and then makes the write
 * named by the second argument, as the controller does. Reports whether it
 * stored or was ended. The other side is TakeBackUncommitted.
 */
final class WriteWhileSignedIn implements RaceScenario
{
    public function __construct(private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $session = app('session.store');
        request()->setLaravelSession($session);
        Auth::login($user);
        SignInEpoch::remember($session, $user);

        $this->barrier->reached('session.epoch');

        try {
            match ($arguments[1]) {
                'pgp' => app(PgpKeyController::class)->update($this->keyUpload(), $user),
                'release' => app(PgpKeyController::class)->release($user),
                'mail' => app(MailSetup::class)->saveSmtp(['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'username' => null, 'password' => null, 'from_address' => 'tesserarr@example.org', 'from_name' => null], Actor::user($user)),
                'general' => app(SettingsRegistry::class)->update([SettingKey::DisplayName->field() => 'Written by the old session'], Actor::user($user)),
                'provider' => app(OidcProviderController::class)->removeLogo((int) OidcProvider::query()->value('id'), $user),
            };
        } catch (AuthenticationException) {
            return ['stored' => false];
        }

        return ['stored' => true];
    }

    /** The form as the router hands it to the controller: validated. */
    private function keyUpload(): UpdatePgpKeyRequest
    {
        $request = UpdatePgpKeyRequest::create('/account/pgp-key', 'PUT', ['pgp_public_key' => TestKeys::pair()[0]]);
        $request->setContainer(app())->validateResolved();

        return $request;
    }
}
