<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\OidcFlow;
use App\Identity\Plex\PlexPinFlow;
use App\Models\User;
use App\Session\SingleUse;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Tests\Support\Passkeys\VirtualAuthenticator;
use Webauthn\PublicKeyCredential;

/*
| Values a session holds for one use (ADR-0043). Two requests of one session that run at the same time have both
| loaded the value before either saved, which is what two stores of one session are here.
*/

beforeEach(fn () => useSessionStorage('database'));

it('gives a value to one of the callers', function () {
    expect(SingleUse::claim('kind', 'value', 60))->toBeTrue()
        ->and(SingleUse::claim('kind', 'value', 60))->toBeFalse()
        ->and(SingleUse::claim('other', 'value', 60))->toBeTrue();
});

it('gives an OIDC flow to one of two callbacks, and a wrong state spends nothing', function () {
    $provider = oidcProvider('single');
    $store = otherProcessStore();
    $store->start();
    $flow = OidcFlow::begin($store, $provider);
    $store->save();
    [$one, $two, $forged] = [loadedSession($store->getId()), loadedSession($store->getId()), loadedSession($store->getId())];

    expect(OidcFlow::pull($forged, $provider, 'wrong'))->toBeNull()
        ->and(OidcFlow::pull($one, $provider, $flow->state))->not->toBeNull()
        ->and(OidcFlow::pull($two, $provider, $flow->state))->toBeNull();
});

it('gives a Plex approval to one of two requests', function () {
    $id = savedSession(['plex' => ['approval' => ['id' => 'approval-one', 'started' => now()->getTimestamp(), 'observed' => now()->getTimestamp()]]]);
    $taken = [];
    foreach ([loadedSession($id), loadedSession($id)] as $store) {
        app('request')->setLaravelSession($store);
        $taken[] = app(PlexPinFlow::class)->pullApproval() !== null;
    }

    expect($taken)->toBe([true, false]);
});

/** An assertion of $authenticator for $options, as the request of a browser would carry it. */
function assertionFor(VirtualAuthenticator $authenticator, array $options): PublicKeyCredential
{
    return WebAuthn::fromJson((string) json_encode($authenticator->assert($options)), PublicKeyCredential::class);
}

it('accepts one assertion per passkey challenge, and a refused one spends nothing', function () {
    $user = User::factory()->create();
    $authenticator = registerPasskeyFor($user);
    $options = app(GenerateVerificationOptions::class)($user);
    $shown = WebAuthn::toBrowserArray($options);
    $verify = app(VerifyPasskey::class);

    $forged = new VirtualAuthenticator;
    expect(fn () => $verify(assertionFor($forged, $shown), $options, $user))->toThrow(InvalidPasskeyException::class)
        ->and($verify(assertionFor($authenticator, $shown), $options, $user)->user_id)->toBe($user->id)
        ->and(fn () => $verify(assertionFor($authenticator, $shown), $options, $user))->toThrow(InvalidPasskeyException::class);
});

it('registers one passkey per challenge', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $options = app(GenerateRegistrationOptions::class)($user);
    $shown = WebAuthn::toBrowserArray($options);
    $store = fn (VirtualAuthenticator $authenticator) => app(StorePasskey::class)(
        $user, 'Laptop', WebAuthn::fromJson((string) json_encode($authenticator->register($shown)), PublicKeyCredential::class), $options,
    );

    $store(new VirtualAuthenticator);

    expect(fn () => $store(new VirtualAuthenticator))->toThrow(InvalidPasskeyException::class)
        ->and($user->passkeys()->count())->toBe(1);
});
