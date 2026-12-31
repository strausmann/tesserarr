<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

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

/** @return list<string> */
function reviewKinds(User $user): array
{
    return array_column(app(SignInReview::class)->entries($user->fresh() ?? $user), 'kind');
}

it('lists what was there before the recovery, not what the recovery added', function () {
    $user = accountWithOtherWays();
    expect(reviewKinds($user))->toBe([]);

    recoverByProvider($user);

    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity'])
        ->and(app(SignInReview::class)->entries($user->fresh())[2]['method'])->toBe('plex');
});

it('has nothing to ask an account that had no other way in', function () {
    $user = User::factory()->create(['username' => 'sam']);

    recoverByProvider($user);

    expect($user->fresh()?->sign_in_review)->toBeNull();
});

it('leaves out what is removed, and what is set up anew', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);

    DB::table('passkeys')->where('user_id', $user->id)->delete();
    $user->fresh()?->forceFill(['two_factor_confirmed_at' => now()])->save();

    expect(reviewKinds($user))->toBe(['identity']);
});

it('shows the list on the account page until the person knows all of it', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);
    // A sign-in after the recovery, which signed the account out everywhere.
    $this->actingAs($user->fresh())->withSession([SignInEpoch::SESSION_KEY => (int) $user->fresh()?->sign_in_epoch]);

    $this->get('/account')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('review', 3));
    $this->post('/account/sign-in-review')->assertRedirect();

    $this->get('/account')->assertInertia(fn (AssertableInertia $page) => $page->has('review', 0));
    expect(DB::table('audit_entries')->where('action', 'user.sign_in_reviewed')->count())->toBe(1);
});

it('keeps the list when the answer cannot be stored', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);
    // The row of the account is gone: the write is refused, nothing is dismissed for anybody else.
    $this->post('/account/sign-in-review')->assertRedirect(route('login'));

    expect(reviewKinds($user))->toHaveCount(3);
});

it('tells the operator the same number when a recovery link is issued', function () {
    $user = accountWithOtherWays();

    expect(app(SignInReview::class)->count($user))->toBe(3);
    $this->artisan('tesserarr:invite:recovery', ['username' => 'kim'])
        ->expectsOutputToContain('(3)')
        ->assertSuccessful();
});

it('notes when a linked sign-in was last used', function () {
    $user = accountWithOtherWays();
    recoverByProvider($user);

    app(SignInReview::class)->used($user, LoginMethod::Plex);

    expect(app(SignInReview::class)->entries($user->fresh())[2]['last_used_at'])->not->toBeNull();
});

it('lists the confirmed address and the PGP key too, until they are changed', function () {
    $user = accountWithOtherWays();
    $user->forceFill(['email' => 'alice@example.test', 'email_confirmed_at' => now()->subWeek(), 'pgp_public_key' => 'a stored key'])->save();
    expect(app(SignInReview::class)->count($user))->toBe(5);

    recoverByProvider($user);
    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity', 'email', 'pgp'])
        ->and(app(SignInReview::class)->entries($user->fresh())[3]['name'])->toBe('alice@example.test');

    // A new address and a new key are the person's own doing.
    $user->fresh()?->forceFill(['email' => 'new@example.test', 'email_confirmed_at' => now(), 'pgp_public_key' => 'another key'])->save();
    expect(reviewKinds($user))->toBe(['passkey', 'totp', 'identity']);
});

it('asks an account whose only other thing is its address', function () {
    $user = User::factory()->create(['username' => 'sam']);
    $user->forceFill(['email' => 'sam@example.test', 'email_confirmed_at' => now()])->save();

    recoverByProvider($user);

    expect(reviewKinds($user))->toBe(['email']);
});
