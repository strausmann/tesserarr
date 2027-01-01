<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Invitations\FirstFactor;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\InvitationStore;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\StorePasskeyForLiveSession;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| Redeeming an invitation with a password or a passkey (task 11, Spec 9.2):
| reserve, then complete with the first factor in one transaction. A passkey
| makes an account without a password. Nothing is confirmed for the session.
*/

/**
 * Lets the reservation of $invitation run out. The conditions are checked by
 * PostgreSQL's now(), which the test's clock travel does not move.
 */
function expireReservation(int $invitation): void
{
    DB::table('invitations')->where('id', $invitation)->update(['reserved_until' => DB::raw("now() - interval '1 minute'")]);
    test()->travel(InvitationService::RESERVATION_MINUTES + 1)->minutes();
}

function newInvitation(): string
{
    return app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
}

/** Reserves $token in the current session; the invitation id. */
function reserveInvitation(string $token, string $ip = '192.0.2.20'): int
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/invite/reserve', ['token' => $token])->assertRedirect()->assertSessionHasNoErrors();

    return (int) Invitation::query()->where('token_hash', Invitation::hashOf($token))->value('id');
}

/** Redeems with a new passkey; the authenticator that holds it. */
function redeemWithPasskey(int $invitation, string $username = 'sam', ?VirtualAuthenticator $authenticator = null): array
{
    $authenticator ??= new VirtualAuthenticator;
    $options = test()->getJson("/invite/{$invitation}/passkey/options?username={$username}")->assertOk()->json('options');
    $response = test()->postJson("/invite/{$invitation}/passkey", ['name' => 'Phone', 'credential' => $authenticator->register($options)]);

    return [$authenticator, $response, $options];
}

it('creates a passkey-only account during redemption without a password', function () {
    $invitation = reserveInvitation(newInvitation());

    [, $response] = redeemWithPasskey($invitation);

    $response->assertOk()->assertJsonStructure(['redirect']);
    $user = User::query()->where('username', 'sam')->sole();
    expect($user->password)->toBeNull()
        ->and($user->passkeys()->count())->toBe(1)
        ->and($user->hasRole('user'))->toBeTrue()
        ->and(Invitation::query()->find($invitation)->redeemed_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

// #208 on the passkey path: the name is taken between the options and the credential; 422 on `username`, the
// invitation stays redeemable, and a second name works on the same reservation.
it('answers 422 on username when the name is taken between the options and the passkey, and keeps the invitation', function () {
    $invitation = reserveInvitation(newInvitation());
    $authenticator = new VirtualAuthenticator;
    $options = $this->getJson("/invite/{$invitation}/passkey/options?username=sam")->assertOk()->json('options');
    User::factory()->create(['username' => 'sam']);

    $this->postJson("/invite/{$invitation}/passkey", ['name' => 'Phone', 'credential' => $authenticator->register($options)])
        ->assertUnprocessable()->assertJsonValidationErrors(['username']);

    expect(Invitation::query()->find($invitation)->redeemed_at)->toBeNull();
    [, $second] = redeemWithPasskey($invitation, 'sam-2');
    $second->assertOk();
    expect(User::query()->where('username', 'sam-2')->exists())->toBeTrue();
});

// I1: the row `passkey/local` or `password/local` made at redemption is no way in of its own.
it('counts an account made by a passkey invitation as one way in, and keeps its last passkey', function () {
    $invitation = reserveInvitation(newInvitation());
    redeemWithPasskey($invitation);
    $user = User::query()->where('username', 'sam')->sole();

    expect($user->identities()->sole()->method)->toBe(LoginMethod::Passkey->value)
        ->and(app(LoginMethodGuard::class)->methods($user))->toBe(1);

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', $user->passkeys()->sole()))->assertStatus(422);
    expect($user->passkeys()->count())->toBe(1);
});

it('counts an account made by a password invitation as one way in', function () {
    $invitation = reserveInvitation(newInvitation());
    $this->post("/invite/{$invitation}/password", ['username' => 'Kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
    $user = User::query()->where('username', 'kim')->sole();

    expect(app(LoginMethodGuard::class)->methods($user))->toBe(1);
});

// Review round 1, M8: the passkey is the account's first factor, its recovery codes are shown once.
it('shows the recovery codes of a passkey made at redemption once', function () {
    $invitation = reserveInvitation(newInvitation());

    [, $response] = redeemWithPasskey($invitation);

    $response->assertOk()->assertJsonPath('redirect', route('account.recovery-codes'));
    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonCount(10, 'codes');
    expect(app(RecoveryCodes::class)->remaining(User::query()->where('username', 'sam')->sole()))->toBe(10);
});

it('creates an account with a password during redemption', function () {
    $invitation = reserveInvitation(newInvitation());

    $this->post("/invite/{$invitation}/password", ['username' => 'Kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect(route('home'));

    $user = User::query()->where('username', 'kim')->sole();
    expect(Hash::check('a-long-password-1', $user->password))->toBeTrue()
        ->and($user->identities()->sole()->method)->toBe(LoginMethod::Password->value);
    $this->assertAuthenticatedAs($user);
});

it('never writes users.email during redemption via password', function () {
    $invitation = reserveInvitation(newInvitation());
    $this->post("/invite/{$invitation}/password", ['username' => 'kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);

    expect(DB::table('users')->where('username', 'kim')->first(['email', 'email_bidx', 'pending_email', 'pending_email_bidx']))
        ->toEqual((object) ['email' => null, 'email_bidx' => null, 'pending_email' => null, 'pending_email_bidx' => null]);
});

it('does not open other password.confirm routes during the first-factor window', function (string $method, string $uri) {
    // The redemption signs the account in but confirms nothing for the
    // session: every security change still needs a fresh second factor.
    $invitation = reserveInvitation(newInvitation());
    redeemWithPasskey($invitation)[1]->assertOk();

    $this->json($method, $uri, ['name' => 'x', 'permissions' => ['catalog.browse'], 'expires' => '90'], ['X-Requested-With' => 'tesserarr'])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required']);
    expect(session('auth.password_confirmed_at'))->toBeNull();
})->with([
    'disable 2fa' => ['DELETE', '/user/two-factor-authentication'],
    'register second passkey' => ['GET', '/user/passkeys/options'],
    'issue token' => ['POST', '/api/v1/app/tokens'],
]);

it('creates no account and keeps the invitation redeemable when the reservation expires without a factor', function () {
    $token = newInvitation();
    $invitation = reserveInvitation($token);
    $before = User::query()->count();

    expireReservation($invitation);

    $this->post("/invite/{$invitation}/password", ['username' => 'kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertForbidden();
    expect(User::query()->count())->toBe($before)
        ->and(Invitation::query()->find($invitation)->redeemed_at)->toBeNull();

    // Free again: a new reservation and a factor redeem it.
    $this->flushSession();
    $again = reserveInvitation($token, '192.0.2.21');
    redeemWithPasskey($again)[1]->assertOk();
});

it('keeps the invitation and makes no account when the passkey does not verify', function () {
    $invitation = reserveInvitation(newInvitation());
    $options = $this->getJson("/invite/{$invitation}/passkey/options?username=sam")->json('options');
    // Answered for another relying party: the attestation does not match.
    $credential = (new VirtualAuthenticator)->register($options, 'evil.example.org');

    $this->postJson("/invite/{$invitation}/passkey", ['name' => 'Phone', 'credential' => $credential])->assertUnprocessable();

    expect(User::query()->count())->toBe(0)
        ->and(Invitation::query()->find($invitation)->redeemed_at)->toBeNull();
    $this->assertGuest();
});

it('leaves no user row when a reservation expires', function () {
    $invitation = reserveInvitation(newInvitation());
    $reserved = (int) DB::table('invitations')->where('id', $invitation)->value('reserved_user_id');

    expireReservation($invitation);

    expect($reserved)->toBeGreaterThan(0)
        ->and(DB::table('users')->where('id', $reserved)->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(0);
});

it('rejects complete after the own reservation expired', function () {
    // H18: an expired own reservation is no way in, even when nobody reserved since.
    $token = newInvitation();
    $reservation = app(InvitationService::class)->reserve($token, '192.0.2.30');
    expireReservation($reservation->invitationId);

    expect(fn () => app(InvitationService::class)->complete(
        $reservation,
        new IdentityClaim(LoginMethod::Password, 'local', (string) $reservation->accountId, username: 'kim'),
        FirstFactor::password('a-long-password-1'),
        '192.0.2.30',
    ))->toThrow(InvitationNotRedeemable::class);
    expect(User::query()->count())->toBe(0);
});

it('binds the new factor of a recovery invitation only on completion', function () {
    $owner = User::factory()->create(['username' => 'lost']);
    $token = app(InvitationService::class)->issue(Actor::cli('test'), InvitationKind::Recovery, $owner)->plainToken;
    $invitation = reserveInvitation($token);
    $authenticator = new VirtualAuthenticator;
    $options = $this->getJson("/invite/{$invitation}/passkey/options")->assertOk()->json('options');

    // Options made, nothing bound yet.
    expect($owner->passkeys()->count())->toBe(0);

    $this->postJson("/invite/{$invitation}/passkey", ['name' => 'New phone', 'credential' => $authenticator->register($options)])->assertOk();
    expect($owner->passkeys()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1);
    $this->assertAuthenticatedAs($owner);
});

it('recovers with a new passkey although the account holds as many as it may', function () {
    $owner = User::factory()->create(['username' => 'lost']);
    for ($i = 0; $i < StorePasskeyForLiveSession::MAX_PASSKEYS; $i++) {
        DB::table('passkeys')->insert(['user_id' => $owner->id, 'name' => 'p'.$i, 'credential_id' => rtrim(base64_encode('passkey-'.$i), '='), 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }
    $token = app(InvitationService::class)->issue(Actor::cli('test'), InvitationKind::Recovery, $owner)->plainToken;
    $invitation = reserveInvitation($token);
    $options = $this->getJson("/invite/{$invitation}/passkey/options")->assertOk()->json('options');

    $this->postJson("/invite/{$invitation}/passkey", ['name' => 'New phone', 'credential' => (new VirtualAuthenticator)->register($options)])->assertOk();

    $this->assertAuthenticatedAs($owner);
    expect($owner->passkeys()->where('name', 'New phone')->whereNull('disabled_at')->exists())->toBeTrue();
});

it('rejects the first-passkey route with another session’s reservation', function () {
    $token = newInvitation();
    $invitation = reserveInvitation($token);
    $mine = session()->get('invitation.reservations.'.$invitation);

    // Another session, without the reservation's secret.
    $this->flushSession();
    $this->getJson("/invite/{$invitation}/passkey/options?username=sam")->assertForbidden();
    // Another session with a made-up secret for that invitation.
    $this->withSession(['invitation.reservations.'.$invitation => [...$mine, 'secret' => str_repeat('x', 43)]])
        ->getJson("/invite/{$invitation}/passkey/options?username=sam")->assertForbidden();

    expect(User::query()->count())->toBe(0);
});

it('uses the reserved user id for the passkey user handle and signs in with the new passkey afterwards', function () {
    $invitation = reserveInvitation(newInvitation());
    $reserved = (int) DB::table('invitations')->where('id', $invitation)->value('reserved_user_id');

    [$authenticator, $response, $options] = redeemWithPasskey($invitation);
    $response->assertOk();

    $user = User::query()->where('username', 'sam')->sole();
    expect($user->id)->toBe($reserved)
        ->and(VirtualAuthenticator::decode($options['user']['id']))->toBe($user->getPasskeyUserHandle());

    auth()->logout();
    $this->flushSession();
    $login = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $authenticator->assert($login)])->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

it('throttles reserve to 5 per hour per address and refuses a sixth reservation of one invitation', function () {
    $token = newInvitation();
    $invitation = Invitation::query()->where('token_hash', Invitation::hashOf($token))->value('id');

    // One invitation, reserved by five sessions from five addresses one after the other.
    foreach (range(1, InvitationStore::MAX_RESERVATIONS) as $i) {
        $this->flushSession();
        expireReservation(reserveInvitation($token, "198.51.100.{$i}"));
    }
    $this->flushSession();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->post('/invite/reserve', ['token' => $token])->assertSessionHasErrors('token');
    expect(DB::table('invitations')->where('id', $invitation)->value('reservation_count'))->toBe(InvitationStore::MAX_RESERVATIONS);

    // Five reservations an hour from one address.
    RateLimiter::clear('x');
    $this->travel(2)->hours();
    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->post('/invite/reserve', ['token' => newInvitation()])->assertRedirect();
        $this->flushSession();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->post('/invite/reserve', ['token' => newInvitation()])->assertTooManyRequests();
});

it('refuses a redemption with a switched-off method', function () {
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::console());
    $invitation = reserveInvitation(newInvitation());

    $this->post("/invite/{$invitation}/password", ['username' => 'kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect(route('invite.show'))->assertSessionHasErrors(['token' => __('invitations.redeem.method_off')]);
    expect(User::query()->count())->toBe(0);
});

it('shows the first-factor step on a page of its own that survives a refused password and a reload', function () {
    $invitation = reserveInvitation(newInvitation());

    $this->get("/invite/{$invitation}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/Redeem')->where('reservation.invitation', $invitation));

    // A password the rules refuse: back to the same step with the error, not a 405.
    $this->from("/invite/{$invitation}")
        ->post("/invite/{$invitation}/password", ['username' => 'kim', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertRedirect("/invite/{$invitation}")->assertSessionHasErrors('password');
    $this->get("/invite/{$invitation}")->assertOk()->assertInertia(fn ($page) => $page->where('reservation.invitation', $invitation));
    expect(User::query()->count())->toBe(0);
});

it('sends another session from the step page back to the start', function () {
    $invitation = reserveInvitation(newInvitation());
    $this->flushSession();

    $this->get("/invite/{$invitation}")->assertRedirect(route('invite.show'))->assertSessionHasErrors('token');
});

it('creates the account under exactly the username the person chose', function (string $chosen) {
    // Codex review: the redemption validated the name, so the account must
    // not get a derived one (".sam" stripped, 64 characters cut).
    $invitation = reserveInvitation(newInvitation());

    $this->post("/invite/{$invitation}/password", ['username' => $chosen, 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect(route('home'));

    expect(User::query()->where('username', $chosen)->exists())->toBeTrue();
    auth()->logout();
    $this->flushSession();
    $this->post(route('login.store'), ['login' => $chosen, 'password' => 'a-long-password-1'])->assertSessionHasNoErrors();
})->with([
    'leading dot' => ['.sam'],
    '64 characters' => [str_repeat('a', 64)],
]);
