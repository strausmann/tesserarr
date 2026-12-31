<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaEvidence;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Passkeys\VirtualAuthenticator;

// What a recovery leaves in place is listed to the account until it has looked (ADR-0037).

/** An account with a passkey, an authenticator app and a linked sign-in. */
function accountWithOtherWays(): User
{
    $user = User::factory()->create(['username' => 'kim']);
    $user->forceFill(['two_factor_secret' => encrypt('A2345A2345A2345A'), 'two_factor_confirmed_at' => now()->subDay()])->save();
    $user->passkeys()->create(['name' => 'Old phone', 'credential_id' => 'review-old', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'review-plex', 'email' => null]);

    return $user;
}

/** Redeems a recovery link of $user with a sign-in at a provider the account did not have. */
function recoverByProvider(User $user): void
{
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
    app(InvitationService::class)->redeem($issued->plainToken, new IdentityClaim(LoginMethod::Oidc, 'example', 'review-new'), '192.0.2.2', factorAcknowledged: true);
}

/** A session of $user that signed in by $method (with exactly the identity $identity), as one after the recovery. */
function signedInBy(User $user, LoginMethod $method, ?int $identity = null): void
{
    $fresh = $user->fresh();
    test()->actingAs($fresh, 'web')->withSession([SignInEpoch::SESSION_KEY => (int) $fresh->sign_in_epoch]);
    $context = SessionAuthContext::upstream($fresh, $method, MfaEvidence::Proven, $method === LoginMethod::Oidc ? 'example' : 'plex', identityId: $identity ?? (int) $fresh->identities()->where('method', $method->value)->orderByDesc('id')->value('id'))->withSecondFactor();
    $context->store(app('session.store'));
    test()->withSession([SessionAuthContext::SESSION_KEY => app('session.store')->get(SessionAuthContext::SESSION_KEY)]);
}

/** @return list<string> */
function reviewKinds(User $user): array
{
    return array_column(app(SignInReview::class)->entries($user->fresh() ?? $user), 'kind');
}

it('lists what was there before the recovery, not what the recovery added', function () {
    $user = accountWithOtherWays();
    expect(reviewKinds($user))->toBe([]);

    recoverByProvider($user);

    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity', 'password'])
        ->and(app(SignInReview::class)->entries($user->fresh())[2]['method'])->toBe('plex');
});

it('has nothing to ask an account that had no other way in', function () {
    $user = User::factory()->create(['username' => 'sam', 'password' => null]);

    recoverByProvider($user);

    expect($user->fresh()?->sign_in_review)->toBeNull();
});

it('drops what is removed, and keeps what somebody else set up anew', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);

    DB::table('passkeys')->where('user_id', $user->id)->delete();
    $user->fresh()?->forceFill(['two_factor_confirmed_at' => now()])->save();

    // A new app that no entitled session set up is still to be looked at.
    expect(reviewKinds($user))->toBe(['totp', 'identity', 'password']);
});

it('shows the list on the account page until the holder of the new way knows all of it', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);
    signedInBy($user, LoginMethod::Oidc);

    $this->get('/account')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('review', 4)
        ->where('reviewAnswer.state', 'factor')->where('reviewAnswer.ways', ['oidc']));

    // A passkey set up in this session is the account's own and confirms.
    $own = $user->passkeys()->create(['name' => 'New phone', 'credential_id' => 'review-own', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
    app(SignInReview::class)->adopt($user->fresh(), app('session.store'), 'passkey', (string) $own->id);
    signedInBy($user, LoginMethod::Oidc);
    $this->get('/account')->assertInertia(fn (AssertableInertia $page) => $page->has('review', 4)->where('reviewAnswer.state', 'ok'));
    $this->withSession(confirmedFor($user, SecurityAction::SignInReview))->post('/account/sign-in-review')->assertRedirect();

    $this->get('/account')->assertInertia(fn (AssertableInertia $page) => $page->has('review', 0));
    expect(DB::table('audit_entries')->where('action', 'user.sign_in_reviewed')->count())->toBe(1);
});

it('lets no session that signed in with something older answer, or take a way away', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);
    $review = app(SignInReview::class);
    $proofs = app(ConfirmationProofs::class);

    // The plex link was there before: its session offers no proof for anything the list is about.
    signedInBy($user, LoginMethod::Plex);
    $session = app('session.store');
    expect($review->mayAnswer($user->fresh(), $session))->toBeFalse()
        ->and($proofs->kindsFor($user->fresh(), SecurityAction::SignInReview, $session))->toBe([])
        ->and($proofs->kindsFor($user->fresh(), SecurityAction::RemovePasskey, $session))->toBe([])
        // Adding stays possible; it just does not become the account's own.
        ->and($proofs->kindsFor($user->fresh(), SecurityAction::AddPasskey, $session))->not->toBe([]);
    $this->get('/account')->assertInertia(fn (AssertableInertia $page) => $page->where('reviewAnswer.state', 'sign_in'));
    $this->post('/account/sign-in-review')->assertSessionHasErrors('confirmation');
    expect(reviewKinds($user))->not->toBe([]);

    // The provider of the recovery: the old passkey still does not count, a new one does.
    signedInBy($user, LoginMethod::Oidc);
    expect($proofs->kindsFor($user->fresh(), SecurityAction::SignInReview, app('session.store')))->toBe([]);
});

it('tells two identities of one provider apart', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $old = $user->identities()->create(['method' => 'oidc', 'provider_key' => 'example', 'subject' => 'intruder', 'email' => null]);
    recoverByProvider($user);
    $review = app(SignInReview::class);

    signedInBy($user, LoginMethod::Oidc, (int) $old->id);
    expect($review->mayAnswer($user->fresh(), app('session.store')))->toBeFalse();
    signedInBy($user, LoginMethod::Oidc);
    expect($review->mayAnswer($user->fresh(), app('session.store')))->toBeTrue();

    // A session that does not know which identity it signed in with may not answer.
    (new SessionAuthContext($user->id, LoginMethod::Oidc, providerKey: 'example'))->store(app('session.store'));
    expect($review->mayAnswer($user->fresh(), app('session.store')))->toBeFalse();
});

it('counts no sign-in by "remember me"', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);

    $own = (int) $user->fresh()->identities()->where('method', 'oidc')->value('id');
    (new SessionAuthContext($user->id, LoginMethod::Oidc, providerKey: 'example', recalled: true, identityId: $own))->store(app('session.store'));

    expect(app(SignInReview::class)->mayAnswer($user->fresh(), app('session.store')))->toBeFalse();
});

it('lists the password and the recovery codes when the recovery brought another way', function () {
    $user = accountWithOtherWays();
    app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
    $this->travel(1)->days();

    recoverByProvider($user);

    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity', 'password', 'codes'])
        ->and(app(SignInReview::class)->entries($user->fresh())[4]['name'])->toBe('10')
        ->and(json_encode($user->fresh()->sign_in_review))->not->toContain((string) $user->fresh()->password);
});

it('removes the old password only while another way in stays', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'sam']);
    $confirmed = fn () => $this->actingAs($user->fresh(), 'web')->withSession(confirmedFor($user, SecurityAction::ChangePassword));

    $confirmed()->delete('/settings/password')->assertSessionHasErrors('password');
    expect($user->fresh()?->password)->not->toBeNull();

    $user->passkeys()->create(['name' => 'Phone', 'credential_id' => 'keeps-one', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
    $confirmed()->delete('/settings/password')->assertSessionHasNoErrors();
    expect($user->fresh()?->password)->toBeNull();
});

it('keeps the list when the answer cannot be stored', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);
    // The row of the account is gone: the write is refused, nothing is dismissed for anybody else.
    $this->post('/account/sign-in-review')->assertRedirect(route('login'));

    expect(reviewKinds($user))->toHaveCount(4);
});

it('tells the operator the same number when a recovery link is issued', function () {
    $user = accountWithOtherWays();

    expect(app(SignInReview::class)->count($user))->toBe(4);
    $this->artisan('tesserarr:invite:recovery', ['username' => 'kim'])
        ->expectsOutputToContain('(4)')
        ->assertSuccessful();
});

it('notes when a linked sign-in was last used', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);

    app(SignInReview::class)->used($user, LoginMethod::Plex);

    expect(app(SignInReview::class)->entries($user->fresh())[2]['last_used_at'])->not->toBeNull();
});

it('lists the confirmed address and the PGP key too, until the holder changes them', function () {
    $user = accountWithOtherWays();
    $user->forceFill(['email' => 'alice@example.test', 'email_confirmed_at' => now()->subWeek(), 'pgp_public_key' => 'a stored key'])->save();
    expect(app(SignInReview::class)->count($user))->toBe(6);

    recoverByProvider($user);
    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity', 'password', 'email', 'pgp'])
        ->and(app(SignInReview::class)->entries($user->fresh())[4]['name'])->toBe('alice@example.test');

    // A new address and key are still listed, unless the session that may answer set them.
    $user->fresh()?->forceFill(['email' => 'new@example.test', 'email_confirmed_at' => now(), 'pgp_public_key' => 'another key'])->save();
    expect(reviewKinds($user))->toContain('email', 'pgp');
    signedInBy($user, LoginMethod::Oidc);
    $review = app(SignInReview::class);
    $review->adopt($user->fresh(), app('session.store'), 'email', 'New@example.test');
    $review->adopt($user->fresh(), app('session.store'), 'pgp', 'another key');
    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity', 'password']);
});

it('asks an account whose only other thing is its address', function () {
    $user = User::factory()->create(['username' => 'sam', 'password' => null]);
    $user->forceFill(['email' => 'sam@example.test', 'email_confirmed_at' => now()])->save();

    recoverByProvider($user);

    expect(reviewKinds($user))->toBe(['email']);
});

it('takes no passkey from before the recovery as the fresh confirmation, and a new one', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $old = registerPasskeyFor($user);
    recoverByProvider($user);
    signedInBy($user, LoginMethod::Oidc);
    // Registered through the routes by a session that may answer: the account's own from here on.
    $new = new VirtualAuthenticator;
    $options = $this->withSession(confirmedFor($user, SecurityAction::AddPasskey))->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'New phone', 'credential' => $new->register($options)])->assertSuccessful();
    $confirm = function (VirtualAuthenticator $with) {
        $options = $this->getJson('/confirmation/sign_in_review/passkey/options')->assertOk()->json('options');

        return $this->postJson('/confirmation/sign_in_review/passkey', ['credential' => $with->assert($options)]);
    };

    $confirm($old)->assertUnprocessable()->assertJsonValidationErrors(['credential' => __('confirmation.passkey_not_new')]);
    $confirm($new)->assertOk();
    $this->post('/account/sign-in-review')->assertSessionHasNoErrors();

    expect(reviewKinds($user))->toBe([]);
});
