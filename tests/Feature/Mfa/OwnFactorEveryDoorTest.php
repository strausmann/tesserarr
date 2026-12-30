<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/*
| An account that has a second factor of its own (a confirmed authenticator
| app or a passkey) is asked for it by every sign-in, in every session,
| whether or not anything makes a factor mandatory for it. Exceptions: a
| passkey sign-in with user verification, and an upstream sign-in whose
| method trusts it, never for an account with administrative rights.
|
| Outcome of a session: 'in', 'challenge' or 'enroll'. Each is checked at a
| page, at the session API and at the channel authorisation.
*/

const OWN_FACTOR_PASSWORD = 'correct-horse-battery';

beforeEach(function () {
    everybodyNeedsMfa(false);
});

/** @return array{User, ?string} the account and the secret of its app */
function doorAccount(string $role, string $factor): array
{
    $user = $role === 'admin'
        ? User::factory()->operator()->create(['password' => OWN_FACTOR_PASSWORD])
        : User::factory()->withRole(Roles::USER)->create(['password' => OWN_FACTOR_PASSWORD]);
    $secret = null;
    if ($factor === 'app') {
        $secret = withConfirmedTotp($user);
    }
    if ($factor === 'passkey') {
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Key', 'credential_id' => 'own-'.$user->id, 'credential' => []]);
    }

    return [$user, $secret];
}

/** What a page, the session API and the channel authorisation answer to the current session of $user. */
function expectDoor(User $user, string $outcome): void
{
    $test = test();
    $channel = ['socket_id' => '1234.5678', 'channel_name' => 'private-App.Models.User.'.$user->id];

    if ($outcome === 'in') {
        $test->get('/account')->assertOk();
        $test->getJson('/api/v1/app/me', ['X-Requested-With' => 'tesserarr'])->assertOk();
        $test->postJson('/broadcasting/auth', $channel)->assertOk();

        return;
    }
    $test->get('/account')->assertRedirect(route('mfa.'.$outcome));
    $test->getJson('/api/v1/app/me', ['X-Requested-With' => 'tesserarr'])->assertForbidden()->assertJsonPath('error', 'mfa_required')->assertJsonPath('next', $outcome);
    $test->postJson('/broadcasting/auth', $channel)->assertForbidden()->assertJsonPath('error', 'mfa_required')->assertJsonPath('next', $outcome);
}

/** What the rule says for an account that has $factor, signed in by a way that proves nothing about it. */
function unproven(string $role, string $factor): string
{
    if ($factor === 'none') {
        return $role === 'admin' ? 'enroll' : 'in';
    }

    return 'challenge';
}

/** @return iterable<string, array{string, string}> */
function roleAndFactor(): iterable
{
    foreach (['user', 'admin'] as $role) {
        foreach (['none', 'app', 'passkey'] as $factor) {
            yield "{$role}, {$factor}" => [$role, $factor];
        }
    }
}

function passwordSignIn(User $user, bool $remember = false): TestResponse
{
    return test()->post(route('login.store'), ['login' => $user->username, 'password' => OWN_FACTOR_PASSWORD, ...($remember ? ['remember' => 'on'] : [])]);
}

it('asks a password sign-in for the own factor, once', function (string $role, string $factor) {
    [$user, $secret] = doorAccount($role, $factor);

    if ($factor === 'app') {
        passwordSignIn($user)->assertRedirect(route('two-factor.login'));
        $this->assertGuest('web');
        $this->post(route('two-factor.login.store'), ['code' => totpCode((string) $secret)])->assertRedirect();
        // Proven at the sign-in: not asked a second time.
        expectDoor($user, 'in');

        return;
    }
    passwordSignIn($user)->assertRedirect();
    expectDoor($user, unproven($role, $factor));
})->with(roleAndFactor(...));

it('asks a session restored by "remember me" for the own factor', function (string $role, string $factor) {
    [$user, $secret] = doorAccount($role, $factor);

    $response = passwordSignIn($user, remember: true);
    if ($factor === 'app') {
        $response->assertRedirect(route('two-factor.login'));
        $response = $this->post(route('two-factor.login.store'), ['code' => totpCode((string) $secret)]);
    }
    $recaller = Auth::guard('web')->getRecallerName();
    $cookie = $response->getCookie($recaller);
    expect($cookie)->not->toBeNull();

    // A later visit: the session is gone, the cookie is not.
    $this->flushSession();
    auth()->forgetGuards();
    $this->withCookie($recaller, (string) $cookie?->getValue());

    expectDoor($user, unproven($role, $factor));
    $this->assertAuthenticatedAs($user);
})->with(roleAndFactor(...));

it('lets a passkey sign-in in without asking again', function (string $role, bool $alsoApp) {
    [$user] = doorAccount($role, 'none');
    $authenticator = registerPasskeyFor($user);
    if ($alsoApp) {
        withConfirmedTotp($user);
    }
    auth()->forgetGuards();
    $this->flushSession();

    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)])->assertSuccessful();

    expectDoor($user, 'in');
})->with(['user', 'admin'])->with(['passkey only' => false, 'passkey and app' => true]);

/** @return iterable<string, array{string, string, UpstreamMfaTrust, string}> role, factor, trust, expected outcome */
function upstreamMatrix(): iterable
{
    foreach (['user', 'admin'] as $role) {
        foreach (['none', 'app', 'passkey'] as $factor) {
            foreach ([UpstreamMfaTrust::RequireOwnFactor, UpstreamMfaTrust::TrustUpstream] as $trust) {
                $outcome = unproven($role, $factor);
                if ($role === 'user' && $trust === UpstreamMfaTrust::TrustUpstream) {
                    $outcome = 'in';
                }
                yield "{$role}, {$factor}, {$trust->value}" => [$role, $factor, $trust, $outcome];
            }
        }
    }
}

it('asks a Plex sign-in for the own factor unless the method trusts it', function (string $role, string $factor, UpstreamMfaTrust $trust, string $outcome) {
    config(['app.url' => 'https://tesserarr.example.org']);
    fakePlex();
    enablePlex();
    app(Settings::class)->set('login.plex.mfa_trust', $trust->value, Actor::cli('test'));
    [$user] = doorAccount($role, $factor);
    plexAccount(4711, $user);

    plexSignIn()->assertRedirect(route('home'));

    expectDoor($user, $outcome);
})->with(upstreamMatrix(...));

it('asks a header sign-in for the own factor unless the method trusts it', function (string $role, string $factor, UpstreamMfaTrust $trust, string $outcome) {
    config(['app.url' => 'https://tesserarr.example.org']);
    enableHeaderAuth();
    app(Settings::class)->set('login.header.mfa_trust', $trust->value, Actor::cli('test'));
    [$user] = doorAccount($role, $factor);
    headerAccount('portal-user-1', $user);

    headerEntry()->assertRedirect(route('home'));

    expectDoor($user, $outcome);
})->with(upstreamMatrix(...));

/** @return iterable<string, array{string, string, UpstreamMfaTrust, bool, string}> role, factor, trust, the token proves a factor, outcome */
function oidcMatrix(): iterable
{
    foreach (upstreamMatrix() as $name => [$role, $factor, $trust, $outcome]) {
        yield $name => [$role, $factor, $trust, false, $outcome];
        yield "{$name}, proven" => [$role, $factor, $trust, true, $outcome];
    }
    foreach (['user', 'admin'] as $role) {
        foreach (['none', 'app', 'passkey'] as $factor) {
            foreach ([false, true] as $proven) {
                $outcome = $proven && $role === 'user' ? 'in' : unproven($role, $factor);
                yield "{$role}, {$factor}, trust_if_proven, ".($proven ? 'proven' : 'not proven') => [$role, $factor, UpstreamMfaTrust::TrustIfProven, $proven, $outcome];
            }
        }
    }
}

it('asks an OIDC sign-in for the own factor unless the provider is trusted for it', function (string $role, string $factor, UpstreamMfaTrust $trust, bool $proven, string $outcome) {
    $provider = oidcProvider(attributes: ['mfa_trust' => $trust]);
    [$user] = doorAccount($role, $factor);
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'subject-1'), AttachReason::Invited);

    oidcSignIn($provider, ['sub' => 'subject-1', 'auth_time' => time(), ...($proven ? ['amr' => ['mfa']] : [])])->assertRedirect(route('home'));

    expectDoor($user, $outcome);
})->with(oidcMatrix(...));

it('asks for the own factor after a recovery invitation was redeemed with a password', function (string $factor) {
    [$user] = doorAccount('user', $factor);
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);

    $this->post(route('invite.reserve'), ['token' => $issued->plainToken])->assertRedirect();
    $this->post(route('invite.password', $issued->invitation->id), ['password' => 'another-horse-battery', 'password_confirmation' => 'another-horse-battery'])
        ->assertRedirect(route('home'));

    expectDoor($user, unproven('user', $factor));
})->with(['none', 'app', 'passkey']);

it('asks a session from before once, and lets it through after a recovery code', function () {
    [$user] = doorAccount('user', 'app');
    $codes = app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');

    $this->signedInWithPasswordOnly($user)->get('/account')->assertRedirect(route('mfa.challenge'));
    $this->get(route('mfa.challenge'))->assertOk();
    $this->post(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])->assertRedirect('/account');

    expectDoor($user, 'in');
});

it('does not ask the session that sets up its first factor', function () {
    [$user] = doorAccount('user', 'none');

    $this->signedInWithPasswordOnly($user)->get('/account')->assertOk();
    $this->postJson('/confirmation/setup_totp/password', ['password' => OWN_FACTOR_PASSWORD])->assertOk();
    $this->postJson(route('two-factor.enable'))->assertOk();
    // Not a factor before its first code: nothing changes yet.
    $this->get('/account')->assertOk();
    $secret = decrypt((string) $user->refresh()->two_factor_secret);
    $this->postJson(route('two-factor.confirm'), ['code' => totpCode($secret)])->assertOk();

    expectDoor($user, 'in');
    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonCount(10, 'codes');
});

it('lets an account without any factor in again once it removed its last one', function () {
    [$user] = doorAccount('user', 'app');

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk();
    auth()->forgetGuards();
    $this->flushSession();

    $this->signedInWithPasswordOnly($user->refresh());
    expectDoor($user, 'in');
});

it('leaves whether an account must have a factor untouched, so a voluntary one can be removed', function () {
    [$user] = doorAccount('user', 'app');
    $policy = app(MfaPolicy::class);

    expect($policy->requiredInSession($user, null))->toBeTrue()
        ->and($policy->requiredFor($user))->toBeFalse();
});

it('counts no second factor from a setup that was never confirmed', function () {
    [$user] = doorAccount('user', 'none');
    $user->forceFill(['two_factor_secret' => encrypt('PENDING')])->save();

    $this->signedInWithPasswordOnly($user);
    expectDoor($user, 'in');
    expect(SessionAuthContext::of(session()->driver(), $user)?->secondFactorAt)->toBeNull();
});
