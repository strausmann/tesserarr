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
use App\Identity\Oidc\OidcProvider;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\ConfirmEmailMail;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Passkeys\VirtualAuthenticator;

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
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Key', 'credential_id' => rtrim(strtr(base64_encode('own-passkey-of-'.$user->id), '+/', '-_'), '='), 'credential' => []]);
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

/** @return array{int, string} the reserved recovery invitation of $user and its token */
function reservedRecovery(User $user): array
{
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
    test()->post(route('invite.reserve'), ['token' => $issued->plainToken])->assertRedirect();

    return [(int) $issued->invitation->id, $issued->plainToken];
}

const RECOVERY_PASSWORD = ['password' => 'another-horse-battery', 'password_confirmation' => 'another-horse-battery'];

it('takes a recovery password at once from an account without a factor', function (string $role) {
    [$user] = doorAccount($role, 'none');
    [$id] = reservedRecovery($user);

    $this->get(route('invite.reserved', $id))->assertInertia(fn (Assert $page) => $page->where('invitation.second_factor', false));
    $this->post(route('invite.password', $id), RECOVERY_PASSWORD)->assertRedirect(route('home'));

    expectDoor($user, unproven($role, 'none'));
})->with(['user', 'admin']);

it('takes a recovery password from an account with a factor only after it was told, and uses the link up then', function (string $role, string $factor) {
    [$user] = doorAccount($role, $factor);
    [$id, $token] = reservedRecovery($user);

    $this->get(route('invite.reserved', $id))->assertInertia(fn (Assert $page) => $page->where('invitation.second_factor', true));

    foreach ([[], ['second_factor_acknowledged' => false]] as $unticked) {
        $this->from(route('invite.reserved', $id))->post(route('invite.password', $id), [...RECOVERY_PASSWORD, ...$unticked])
            ->assertRedirect(route('invite.reserved', $id))->assertSessionHasErrors('second_factor_acknowledged');
    }
    $this->assertGuest('web');
    expect(Invitation::query()->findOrFail($id)->redeemed_at)->toBeNull()
        ->and(app(InvitationService::class)->find($token))->not->toBeNull();

    $this->post(route('invite.password', $id), [...RECOVERY_PASSWORD, 'second_factor_acknowledged' => true])->assertRedirect(route('home'));

    expectDoor($user, 'challenge');
})->with(['user', 'admin'])->with(['app', 'passkey']);

it('lets a recovery with a new passkey in, whatever factor the account had', function (string $role, string $factor) {
    [$user] = doorAccount($role, $factor);
    [$id] = reservedRecovery($user);

    $options = $this->getJson(route('invite.passkey-options', $id))->assertOk()->json('options');
    $this->postJson(route('invite.passkey', $id), ['name' => 'New key', 'credential' => (new VirtualAuthenticator)->register($options)])->assertOk();

    expectDoor($user, 'in');
})->with(roleAndFactor(...));

it('tells who holds no recovery link nothing about a factor', function () {
    [$user] = doorAccount('user', 'app');

    $this->post(route('invite.check'), ['token' => str_repeat('a', 43)])->assertSessionHasErrors('token');
    $this->get(route('invite.show'))->assertInertia(fn (Assert $page) => $page->where('invitation', null));
    $this->post(route('invite.check'), ['token' => app(InvitationService::class)->issue(Actor::cli('test'))->plainToken])
        ->assertInertia(fn (Assert $page) => $page->where('invitation.second_factor', false));
});

it('leaves the pages whose link carries the proof open to a session that owes its factor', function () {
    [$user] = doorAccount('user', 'app');
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    $this->signedInWithPasswordOnly($user)->get('/email/confirm')->assertOk();
    $this->get('/invite')->assertOk();
    $this->post(route('invite.check'), ['token' => $token])->assertOk();
    // A wrong token is refused by the confirmation itself, not by the door.
    $this->from('/email/confirm')->post(route('email.confirm'), ['token' => 'not-a-token'])
        ->assertRedirect('/email/confirm')->assertSessionHasErrors('token');
    // Everything else stays behind the door.
    $this->get('/account')->assertRedirect(route('mfa.challenge'));
});

it('confirms an address through its link in a session that owes its factor', function () {
    Mail::fake();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    [$user] = doorAccount('user', 'app');
    app(EmailConfirmation::class)->request($user, 'kim@example.org', Actor::user($user));
    $token = '';
    Mail::assertQueued(ConfirmEmailMail::class, function (ConfirmEmailMail $mail) use (&$token) {
        $token = substr($mail->url, (int) strrpos($mail->url, '#') + 1);

        return true;
    });

    $this->signedInWithPasswordOnly($user)->post(route('email.confirm'), ['token' => $token])->assertSessionHasNoErrors();

    expect($user->refresh()->email_confirmed_at)->not->toBeNull();
});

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

/** Redeems the recovery invitation $token through an upstream way, as its buttons do. */
function redeemUpstream(string $way, string $token, bool $acknowledged, UpstreamMfaTrust $trust, bool $proven = false): TestResponse
{
    $tick = $acknowledged ? ['second_factor_acknowledged' => '1'] : [];
    config(['app.url' => 'https://tesserarr.example.org']);
    if ($way === 'oidc') {
        $provider = OidcProvider::query()->where('slug', 'home')->first() ?? oidcProvider(attributes: ['mfa_trust' => $trust]);

        return oidcSignIn($provider, ['sub' => 'recovered', 'auth_time' => time(), ...($proven ? ['amr' => ['mfa']] : [])], ['intent' => 'redeem', 'token' => $token, ...$tick]);
    }
    if ($way === 'plex') {
        fakePlex();
        enablePlex();
        app(Settings::class)->set('login.plex.mfa_trust', $trust->value, Actor::cli('test'));

        return plexSignIn(['intent' => 'redeem', 'token' => $token, ...$tick]);
    }
    enableHeaderAuth();
    app(Settings::class)->set('login.header.mfa_trust', $trust->value, Actor::cli('test'));
    test()->post(route('header.invitation'), ['token' => $token, ...$tick]);

    return headerEntry();
}

it('does not use a recovery link up through a way that leaves the factor unproven and unacknowledged', function (string $way, string $role, UpstreamMfaTrust $trust) {
    [$user] = doorAccount($role, 'app');
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
    $trusted = $role === 'user' && $trust === UpstreamMfaTrust::TrustUpstream;

    $response = redeemUpstream($way, $issued->plainToken, false, $trust);

    $invitation = Invitation::query()->findOrFail($issued->invitation->id);
    if ($trusted) {
        $response->assertRedirect(route('home'));
        expect($invitation->redeemed_at)->not->toBeNull();
        expectDoor($user, 'in');

        return;
    }
    $response->assertRedirect(route('invite.show'))->assertSessionHasErrors(['token' => __('invitations.redeem.second_factor_reopen')]);
    $this->assertGuest('web');
    expect($invitation->redeemed_at)->toBeNull();

    // The same link, ticked: used up, and the factor is asked for.
    $this->flushSession();
    redeemUpstream($way, $issued->plainToken, true, $trust)->assertRedirect(route('home'));
    expect($invitation->refresh()->redeemed_at)->not->toBeNull();
    expectDoor($user, 'challenge');
})->with(['oidc', 'plex', 'header'])->with(['user', 'admin'])->with([UpstreamMfaTrust::RequireOwnFactor, UpstreamMfaTrust::TrustUpstream]);

it('needs no tick when the ID token itself proves a factor and the provider is trusted for that', function () {
    [$user] = doorAccount('user', 'passkey');
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);

    redeemUpstream('oidc', $issued->plainToken, false, UpstreamMfaTrust::TrustIfProven, proven: true)->assertRedirect(route('home'));

    expect(Invitation::query()->findOrFail($issued->invitation->id)->redeemed_at)->not->toBeNull();
    expectDoor($user, 'in');
});

it('names the providers that need the tick', function (string $role, UpstreamMfaTrust $trust, bool $locked) {
    $provider = oidcProvider(attributes: ['mfa_trust' => $trust]);
    enablePlex();
    app(Settings::class)->set('login.plex.mfa_trust', $trust->value, Actor::cli('test'));
    [$user] = doorAccount($role, 'app');
    $token = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user)->plainToken;

    $this->post(route('invite.check'), ['token' => $token])->assertInertia(fn (Assert $page) => $page
        ->where('invitation.unproven', $locked ? ['oidc:'.$provider->slug, 'plex'] : [])
        ->where('owes', null));
})->with([
    'user, asks for its factor' => ['user', UpstreamMfaTrust::RequireOwnFactor, true],
    'user, trusted' => ['user', UpstreamMfaTrust::TrustUpstream, false],
    'admin, trusted' => ['admin', UpstreamMfaTrust::TrustUpstream, true],
    'user, trusted if proven' => ['user', UpstreamMfaTrust::TrustIfProven, true],
]);

it('offers a half signed-in person the factor or signing out, and the link works after signing out', function () {
    [$user] = doorAccount('user', 'passkey');
    $token = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user)->plainToken;

    $this->signedInWithPasswordOnly($user)->post(route('invite.check'), ['token' => $token])
        ->assertInertia(fn (Assert $page) => $page->where('owes', 'challenge')->where('invitation.account', $user->username));
    $this->postJson(route('logout'))->assertNoContent();
    $this->assertGuest('web');
    $this->post(route('invite.check'), ['token' => $token])->assertInertia(fn (Assert $page) => $page->where('owes', null));
    $this->post(route('invite.reserve'), ['token' => $token])->assertRedirect(route('invite.reserved', Invitation::query()->sole()->id));
});

it('tells an account that still has to set a factor up to do that or to sign out', function () {
    [$user] = doorAccount('admin', 'none');
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    $this->signedInWithPasswordOnly($user)->post(route('invite.check'), ['token' => $token])
        ->assertInertia(fn (Assert $page) => $page->where('owes', 'enroll'));
});

it('answers a form and a background reload of an open page without sending it away', function () {
    [$user] = doorAccount('user', 'app');
    $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];
    $required = ['error' => 'mfa_required', 'next' => 'challenge', 'background' => false];

    $this->signedInWithPasswordOnly($user);
    $this->put('/account/pgp-key', ['pgp_public_key' => 'x'], $inertia)->assertForbidden()->assertJson($required);
    $this->get('/account', [...$inertia, 'X-Inertia-Partial-Component' => 'account/Security', 'X-Inertia-Partial-Data' => 'ways'])
        ->assertForbidden()->assertJson([...$required, 'background' => true]);
    $this->postJson('/broadcasting/auth')->assertForbidden()->assertJsonPath('background', true);
    // A visit is the person leaving the page anyway.
    $this->get('/account', $inertia)->assertRedirect(route('mfa.challenge'));
});
