<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProvider;
use App\Invitations\InvitationService;
use App\Mail\IdentityAutoLinkedMail;
use App\Mfa\FactorReset;
use App\Mfa\MfaPolicy;
use App\Mfa\SecurityAction;
use App\Mfa\TotpSecrets;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Privacy\BlindIndex;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
| Auto-link (Spec 16.17 a, task 13): an OIDC sign-in without an identity is
| bound to an existing account through its confirmed address, only when the
| provider has the option on, the ID token says email_verified: true, and
| none of the limits the operator confirmed (24.11.2026) applies: no
| administrative account, an own second factor that the first sign-in must
| prove, no locked account, no other sub at the same provider. Every
| auto-link is logged and mailed.
*/

beforeEach(fn () => Mail::fake());

/** A plain account with the confirmed address sam@example.org and an authenticator app. */
function linkable(): User
{
    $user = User::factory()->withRole(Roles::USER)->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);
    withConfirmedTotp($user);

    return $user;
}

function autoLinkProvider(array $attributes = []): OidcProvider
{
    return oidcProvider(attributes: array_merge(['auto_link_by_verified_email' => true], $attributes));
}

const VERIFIED = ['sub' => 'new-sub', 'email' => 'sam@example.org', 'email_verified' => true];

it('does not auto-link by default', function () {
    linkable();
    $provider = oidcProvider();

    expect($provider->fresh()?->auto_link_by_verified_email)->toBeFalse();
    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('oidc.no_account')]);

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

it('does not auto-link when email_verified is false or the string "true"', function (mixed $verified) {
    linkable();

    oidcSignIn(autoLinkProvider(), [...VERIFIED, 'email_verified' => $verified])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
})->with([false, 'true', 1, null]);

it('does not auto-link to an unconfirmed account address', function () {
    $user = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($user);
    // Entered, link not opened yet: an address without email_confirmed_at, and the same as pending.
    $user->forceFill([
        'email' => 'sam@example.org', 'email_bidx' => BlindIndex::of('sam@example.org'), 'email_confirmed_at' => null,
        'pending_email' => 'sam@example.org', 'pending_email_bidx' => BlindIndex::of('sam@example.org'),
    ])->save();

    oidcSignIn(autoLinkProvider(), VERIFIED)->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

it('auto-links when the option is on, email_verified is true and the account address is confirmed, and logs it', function () {
    $user = linkable();
    $provider = autoLinkProvider();

    oidcSignIn($provider, VERIFIED)->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    $identity = Identity::query()->sole();
    expect($identity->user_id)->toBe($user->id)
        ->and($identity->provider_key)->toBe('oidc:'.$provider->id)
        ->and($identity->subject)->toBe('new-sub')
        ->and($identity->requires_own_factor)->toBeTrue();
    $entry = AuditEntry::query()->where('action', AuditAction::IdentityAutoLinked->value)->sole();
    expect($entry->context)->toBe(['provider' => $provider->id])
        ->and($entry->subject_id)->toBe($user->id);
    // The account address is never written by a sign-in.
    expect($user->fresh()?->email)->toBe('sam@example.org');
});

it('never auto-links when two identities share the provider address but no confirmed account matches', function () {
    $provider = autoLinkProvider();
    $other = oidcProvider('other');
    foreach (['a', 'b'] as $sub) {
        $owner = User::factory()->withRole(Roles::USER)->create();
        withConfirmedTotp($owner);
        app(IdentityLinker::class)->attach($owner, new IdentityClaim(LoginMethod::Oidc, $other->key(), $sub, email: 'sam@example.org'), AttachReason::Invited);
    }

    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->where('provider_key', $provider->key())->count())->toBe(0);
});

it('never auto-links to an account with any administrative permission', function (Permission $permission) {
    $user = accountWithCustomRole($permission);
    $user->forceFill(['email' => 'sam@example.org', 'email_bidx' => BlindIndex::of('sam@example.org'), 'email_confirmed_at' => now()])->save();
    withConfirmedTotp($user);

    oidcSignIn(autoLinkProvider(), VERIFIED)->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
})->with(fn () => array_map(fn (Permission $p) => [$p], Permission::administrative()));

it('requires the account’s own second factor on the first auto-linked sign-in even when mfa_trust is trust', function () {
    $user = linkable();
    $provider = autoLinkProvider(['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);

    oidcSignIn($provider, [...VERIFIED, 'amr' => ['mfa']])->assertRedirect(route('home'));
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));

    // A second sign-in through the identity before the factor was proven: still the own factor.
    auth()->logout();
    oidcSignIn($provider, VERIFIED)->assertRedirect();
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));

    // Once proven, the identity counts by the provider's trust setting again.
    $this->post(route('mfa.challenge.totp'), ['code' => totpCode(decrypt((string) $user->two_factor_secret))])->assertRedirect();
    $this->get(route('account'))->assertOk();
    expect(Identity::query()->sole()->requires_own_factor)->toBeFalse();
    auth()->logout();
    oidcSignIn($provider, VERIFIED)->assertRedirect();
    $this->get(route('account'))->assertOk();
});

it('does not auto-link an account without its own second factor', function () {
    User::factory()->withRole(Roles::USER)->withConfirmedEmail('sam@example.org')->create();

    oidcSignIn(autoLinkProvider(), VERIFIED)->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

it('does not auto-link a locked account', function () {
    $user = linkable();
    $user->forceFill(['locked_at' => now()])->save();

    oidcSignIn(autoLinkProvider(), VERIFIED)->assertRedirect(route('login'));

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

it('rejects auto-linking when the account already has an identity at this provider with another sub', function () {
    $user = linkable();
    $provider = autoLinkProvider();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'earlier-sub'), AttachReason::Invited);

    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $this->assertGuest();
    expect(Identity::query()->pluck('subject')->all())->toBe(['earlier-sub'])
        ->and(AuditEntry::query()->where('action', AuditAction::IdentityAutoLinkConflict->value)->sole()->context)->toBe(['provider' => $provider->id]);
});

it('notifies the confirmed account address on every auto-link', function () {
    $user = linkable();
    $first = autoLinkProvider();
    $second = oidcProvider('second', ['auto_link_by_verified_email' => true, 'display_name' => 'Firm']);

    oidcSignIn($first, VERIFIED)->assertRedirect();
    auth()->logout();
    oidcSignIn($second, VERIFIED)->assertRedirect();
    auth()->logout();
    // A later sign-in through an existing identity is no auto-link.
    oidcSignIn($first, VERIFIED)->assertRedirect();

    Mail::assertQueued(IdentityAutoLinkedMail::class, 2);
    Mail::assertQueued(IdentityAutoLinkedMail::class, fn (IdentityAutoLinkedMail $mail) => $mail->hasTo('sam@example.org') && $mail->provider === 'Firm' && $mail->username === 'sam');
    expect(new IdentityAutoLinkedMail('sam', 'Firm'))->toBeInstanceOf(ShouldBeEncrypted::class);
});

it('ignores email_verified from the userinfo endpoint', function () {
    linkable();
    // The ID token has the address without email_verified; a userinfo endpoint would say true.
    $provider = autoLinkProvider();
    fakeIdp()->addIssuer($provider->issuer, discovery: ['userinfo_endpoint' => rtrim($provider->issuer, '/').'/userinfo']);

    oidcSignIn($provider, ['sub' => 'new-sub', 'email' => 'sam@example.org'])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(fakeIdp()->lastRequestTo('/userinfo'))->toBeNull();
});

it('keeps the own factor of an auto-linked identity when it redeems an invitation (Codex review)', function () {
    $user = linkable();
    $provider = autoLinkProvider(['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);
    oidcSignIn($provider, VERIFIED)->assertRedirect();
    auth()->logout();

    // The same identity with an unused access invitation: the redemption adopts the
    // existing identity, and its pending own factor stays.
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    oidcSignIn($provider, VERIFIED, ['intent' => 'redeem', 'token' => $token])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));
});

it('decides again under the account lock whether the account may be bound (Codex review)', function () {
    $user = linkable();
    $provider = autoLinkProvider();
    // Between the choice of the candidate and the lock, the account becomes an operator.
    app()->instance(ConcurrencyBarrier::class, new class($user) implements ConcurrencyBarrier
    {
        public function __construct(private User $user) {}

        public function reached(string $point): void
        {
            $this->user->syncRoles([Roles::OPERATOR]);
        }
    });

    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('oidc.no_account')]);

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

it('binds no identity when the provider changed its issuer during the sign-in (Codex review)', function () {
    linkable();
    $provider = autoLinkProvider();
    // Between the token check and the binding, an operator moves the provider to another issuer.
    app()->instance(ConcurrencyBarrier::class, new class($provider) implements ConcurrencyBarrier
    {
        public function __construct(private OidcProvider $provider) {}

        public function reached(string $point): void
        {
            DB::table('oidc_providers')->where('id', $this->provider->id)->update(['issuer' => 'https://other-idp.example.net/']);
        }
    });

    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0);
});

// Task review M3: the same lock on the way of an invitation, which binds an identity too.
it('binds no identity when the provider changed its issuer during a redemption', function () {
    $provider = oidcProvider();
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    app()->instance(ConcurrencyBarrier::class, new class($provider) implements ConcurrencyBarrier
    {
        public function __construct(private OidcProvider $provider) {}

        public function reached(string $point): void
        {
            if ($point === 'identity.create') {
                DB::table('oidc_providers')->where('id', $this->provider->id)->update(['issuer' => 'https://other-idp.example.net/']);
            }
        }
    });

    oidcSignIn($provider, ['sub' => 'new-person', 'preferred_username' => 'kim'], ['intent' => 'redeem', 'token' => $token])
        ->assertRedirect(route('invite.show'))->assertSessionHasErrors(['token' => __('oidc.failed')]);

    $this->assertGuest();
    expect(Identity::query()->count())->toBe(0)
        ->and(User::query()->where('username', 'kim')->exists())->toBeFalse();
});

/*
| Task review I1: the own factor the auto-link relied on can go away later
| (the holder removes it, an operator resets it after a lost device). The
| identity must not become the way to set up a new one: whoever controls the
| address at the provider would then own the account. The account below has
| no password, so a fresh upstream sign-in would otherwise be its proof for
| the first factor (UpstreamBootstrap).
*/

/** A passwordless account, auto-linked at $provider through a sign-in whose own factor was never proven. */
function autoLinkedPasswordless(OidcProvider $provider): User
{
    $user = linkable();
    $user->forceFill(['password' => null])->save();
    oidcSignIn($provider, VERIFIED)->assertRedirect(route('home'));
    test()->assertAuthenticatedAs($user);
    expect(Identity::query()->sole()->requires_own_factor)->toBeTrue();
    auth()->logout();
    test()->flushSession();

    return $user->fresh();
}

it('refuses a sign-in through an auto-linked identity once the account lost its own factor (task review I1)', function (Closure $loseFactor) {
    $provider = autoLinkProvider(['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);
    $user = autoLinkedPasswordless($provider);

    $loseFactor(User::factory()->operator()->create(), $user);
    auth()->forgetGuards();
    test()->flushSession();
    expect(app(MfaPolicy::class)->hasSecondFactor($user->fresh()))->toBeFalse();

    // Whoever controls the address at the provider signs in again.
    oidcSignIn($provider, VERIFIED)->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('oidc.failed')]);

    $this->assertGuest();
    $this->postJson('/confirmation/setup_totp/upstream')->assertUnauthorized();
    expect(Identity::query()->sole()->requires_own_factor)->toBeTrue()
        ->and($user->fresh()?->two_factor_secret)->toBeNull();
    $entry = AuditEntry::query()->where('action', AuditAction::IdentityAutoLinkRefused->value)->sole();
    expect($entry->context)->toBe(['provider' => $provider->id])
        ->and($entry->subject_id)->toBe($user->id);
})->with([
    'the holder removes the app' => [fn (User $operator, User $sam) => test()->actingAs($sam)->withSession(confirmedFor($sam, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk()],
    'an operator resets the app' => [fn (User $operator, User $sam) => app(FactorReset::class)->reset($operator, $sam, 'totp')],
]);

it('never lets a session of an auto-linked identity set up the first factor after the own one went away (task review I1)', function () {
    $provider = autoLinkProvider(['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);
    $user = linkable();
    $user->forceFill(['password' => null])->save();
    oidcSignIn($provider, VERIFIED)->assertRedirect(route('home'));
    $this->assertAuthenticatedAs($user);
    keepSessionId();
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));

    // The holder removes the app on another device while this session waits at the challenge.
    TotpSecrets::revoke($user->fresh());
    // The next request loads the account afresh (the test client keeps the signed-in instance otherwise).
    auth()->forgetGuards();

    // The upstream sign-in of this session is no proof for a first factor of this account.
    $this->getJson('/confirmation/setup_totp')->assertJsonMissing(['kinds' => ['upstream_bootstrap']]);
    expect($this->postJson('/confirmation/setup_totp/upstream')->status())->not->toBe(200);
    expect($this->postJson(route('two-factor.enable'))->status())->not->toBe(200);
    $this->get(route('account'))->assertRedirect(route('login'));
    $this->assertGuest();
    expect($user->fresh()?->two_factor_secret)->toBeNull()
        ->and(Identity::query()->sole()->requires_own_factor)->toBeTrue();
});
