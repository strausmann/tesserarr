<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Identity\DisabledSignIns;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Identity\SignInMethodsInUse;
use App\Identity\SignInPausedNotice;
use App\Invitations\FirstFactor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Mail\ConfirmEmailMail;
use App\Mail\RecoveryRejectedMail;
use App\Mail\SignInPausedMail;
use App\Mfa\ConfirmationProofs;
use App\Mfa\FactorReset;
use App\Mfa\MfaEvidence;
use App\Mfa\MfaPolicy;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use App\Tokens\TokenIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| What a recovery switches off (ADR-0037): every way to sign in but the one it set up or was used with, at once or,
| where the account has a second factor the redemption did not prove, once the new way has proven it.
*/

const NEW_PASSWORD = 'a-long-new-password-1';

/** An account with a password, a passkey and a Plex link. */
function accountWithWays(): array
{
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $passkey = registerPasskeyFor($user);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
    auth()->logout();
    session()->flush();

    return [$user->fresh(), $passkey];
}

/** Redeems a recovery link of $user with a new password, the second factor acknowledged. */
function recoverByPassword(User $user): void
{
    $invitations = app(InvitationService::class);
    $issued = $invitations->issue(Actor::console(), InvitationKind::Recovery, $user);
    $reservation = $invitations->reserve($issued->plainToken, '192.0.2.2');
    $claim = new IdentityClaim(LoginMethod::Password, 'local', (string) $user->id);
    $invitations->complete($reservation, $claim, FirstFactor::password(NEW_PASSWORD), '192.0.2.2', factorAcknowledged: true);
}

/** Redeems a recovery link of $user with a sign-in at a provider the account did not have. */
function recoverByUpstream(User $user, LoginMethod $method = LoginMethod::Oidc, string $key = 'oidc:999', string $subject = 'new-subject'): void
{
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
    app(InvitationService::class)->redeem($issued->plainToken, new IdentityClaim($method, $key, $subject), '192.0.2.2', factorAcknowledged: true);
}

/** @return list<string> */
function switchedOff(User $user): array
{
    return array_column(app(DisabledSignIns::class)->entries($user->fresh()), 'way');
}

function passwordLogin(string $password = 'password', string $login = 'kim')
{
    return test()->post(route('login.store'), ['login' => $login, 'password' => $password]);
}

function passkeyLogin(VirtualAuthenticator $authenticator)
{
    $options = test()->getJson(route('passkey.login-options'))->assertOk()->json('options');

    return test()->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)]);
}

function leave(): void
{
    auth()->logout();
    session()->flush();
}

describe('at once, on an account without a second factor', function () {
    it('switches off every other way and deletes nothing', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);

        recoverByUpstream($user);

        expect(switchedOff($user))->toBe(['password', 'identity'])
            ->and($user->fresh()?->password)->not->toBeNull()
            ->and($user->fresh()?->hasPassword())->toBeFalse()
            ->and(DB::table('identities')->where('user_id', $user->id)->where('method', 'plex')->exists())->toBeTrue()
            ->and(DB::table('audit_entries')->where('action', 'user.sign_ins_disabled')->count())->toBe(1);
    });

    it('keeps the identity the redemption was used with', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);

        recoverByUpstream($user, LoginMethod::Plex, 'plex', '4711');

        expect(switchedOff($user))->toBe(['password']);
    });

    it('switches off again what a second recovery did not set up', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        recoverByUpstream($user);
        app(DisabledSignIns::class)->enable($user->fresh(), 'password', null);

        recoverByUpstream($user, LoginMethod::Plex, 'plex', '4712');

        expect(switchedOff($user))->toBe(['password', 'identity']);
    });
});

describe('each way, switched off and allowed again', function () {
    it('refuses the old password with the reason, and takes it once allowed', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        recoverByUpstream($user);

        passwordLogin()->assertSessionHasErrors(['login' => __('auth.way_disabled')]);
        $this->assertGuest();
        // Whoever has the wrong password learns nothing.
        passwordLogin('wrong')->assertSessionHasErrors('login');
        expect(session('errors')->first('login'))->not->toBe(__('auth.way_disabled'));

        app(DisabledSignIns::class)->enable($user->fresh(), 'password', null);
        passwordLogin()->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    });

    it('refuses an old passkey as a sign-in, takes it as the second step, and as a sign-in once allowed', function () {
        [$user, $passkey] = accountWithWays();
        recoverByPassword($user);
        passwordLogin(NEW_PASSWORD);
        // The second factor of the account is the passkey: it still counts, and proves the new way.
        $options = $this->getJson(route('mfa.challenge.passkey-options'))->assertOk()->json('options');
        $this->postJson(route('mfa.challenge.passkey'), ['credential' => $passkey->assert($options)])->assertSuccessful();
        $this->get('/account')->assertOk();
        expect(switchedOff($user))->toBe(['passkey', 'identity']);
        leave();

        passkeyLogin($passkey)->assertUnprocessable()->assertJsonValidationErrors(['credential' => __('auth.way_disabled')]);
        $this->assertGuest();

        app(DisabledSignIns::class)->enable($user->fresh(), 'passkey', (int) $user->passkeys()->value('id'));
        passkeyLogin($passkey)->assertSuccessful();
        $this->assertAuthenticated();
    });

    it('refuses a switched-off OIDC link, and takes it once allowed', function () {
        $provider = oidcProvider();
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $identity = $user->identities()->create(['method' => 'oidc', 'provider_key' => $provider->key(), 'subject' => 'subject-1', 'email' => null]);
        recoverByUpstream($user, LoginMethod::Plex, 'plex', '4711');

        oidcSignIn($provider, ['sub' => 'subject-1'])->assertSessionHasErrors(['oidc' => __('auth.way_disabled')]);
        $this->assertGuest();

        app(DisabledSignIns::class)->enable($user->fresh(), 'identity', (int) $identity->id);
        oidcSignIn($provider, ['sub' => 'subject-1']);
        $this->assertAuthenticatedAs($user);
    });

    it('refuses a switched-off Plex link, and takes it once allowed', function () {
        config(['app.url' => 'https://tesserarr.example.org']);
        fakePlex();
        enablePlex();
        $user = plexAccount(4711);
        recoverByUpstream($user);

        plexSignIn()->assertSessionHasErrors(['plex' => __('auth.way_disabled')]);
        $this->assertGuest();

        app(DisabledSignIns::class)->enable($user->fresh(), 'identity', (int) $user->identities()->where('method', 'plex')->value('id'));
        plexSignIn();
        $this->assertAuthenticatedAs($user);
    });

    it('shows why a switched-off header sign-in is refused, and takes it once allowed', function () {
        config(['app.url' => 'https://tesserarr.example.org']);
        enableHeaderAuth();
        $user = headerAccount('portal-user-1');
        recoverByUpstream($user);

        headerEntry()->assertRedirect(route('login'))->assertSessionHasErrors(['header' => __('auth.way_disabled')]);
        $this->assertGuest();

        app(DisabledSignIns::class)->enable($user->fresh(), 'identity', (int) $user->identities()->where('method', 'header')->value('id'));
        headerEntry();
        $this->assertAuthenticatedAs($user);
    });

    it('takes no switched-off link through an invitation for somebody else either', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
        recoverByUpstream($user);
        $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Access);

        expect(fn () => app(InvitationService::class)->redeem($issued->plainToken, new IdentityClaim(LoginMethod::Plex, 'plex', '4711'), '192.0.2.3'))
            ->toThrow(InvitationNotRedeemable::class);
    });
});

describe('with a second factor the redemption does not prove', function () {
    it('changes nothing until the new way has proven it', function () {
        [$user, $passkey] = accountWithWays();
        $secret = withConfirmedTotp($user);

        recoverByPassword($user);

        // A stolen link without the factor locks nobody out.
        expect(switchedOff($user))->toBe([])
            ->and($user->fresh()?->recovery_pending)->toBe(['way' => 'password', 'id' => null]);
        passkeyLogin($passkey)->assertSuccessful();
        $this->get('/account')->assertOk();
        expect(switchedOff($user))->toBe([]);
        leave();

        passwordLogin(NEW_PASSWORD)->assertRedirect();
        expect(switchedOff($user))->toBe([]);
        $this->post(route('two-factor.login.store'), ['code' => totpCode($secret)]);
        $epoch = $user->fresh()?->sign_in_epoch;
        $this->get('/account')->assertOk();

        expect(switchedOff($user))->toBe(['passkey', 'identity'])
            ->and($user->fresh()?->recovery_pending)->toBeNull()
            // Sessions of the older ways end; this one goes on.
            ->and($user->fresh()?->sign_in_epoch)->toBeGreaterThan($epoch);
        $this->get('/account')->assertOk();
    });

    it('is not moved by another way or by "remember me" proving the factor', function () {
        [$user] = accountWithWays();
        recoverByPassword($user);
        $user = $user->fresh();
        $disabled = app(DisabledSignIns::class);

        $plex = (int) $user->identities()->where('method', 'plex')->value('id');
        $disabled->proved($user, SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex', identityId: $plex)->withSecondFactor(), session()->driver());
        $disabled->proved($user, SessionAuthContext::password($user, recalled: true)->withSecondFactor(), session()->driver());

        expect(switchedOff($user))->toBe([]);
    });

    it('waits for exactly the identity that was noted', function () {
        [$user] = accountWithWays();
        recoverByUpstream($user, LoginMethod::Plex, 'plex-new', 'new');
        $user = $user->fresh();
        $new = (int) $user->identities()->where('provider_key', 'plex-new')->value('id');
        $old = (int) $user->identities()->where('provider_key', 'plex')->value('id');
        $disabled = app(DisabledSignIns::class);
        $context = fn (int $id) => SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex', identityId: $id)->withSecondFactor();

        $disabled->proved($user, $context($old), session()->driver());
        expect(switchedOff($user))->toBe([]);
        $disabled->proved($user, $context($new), session()->driver());
        expect(switchedOff($user))->toBe(['password', 'passkey', 'identity']);
    });

    it('lets the note lapse when the noted way is removed or replaced', function () {
        [$user] = accountWithWays();
        recoverByUpstream($user, LoginMethod::Plex, 'plex-new', 'new');
        expect(app(DisabledSignIns::class)->pending($user->fresh()))->not->toBeNull();
        $user->identities()->where('provider_key', 'plex-new')->delete();
        expect(app(DisabledSignIns::class)->pending($user->fresh()))->toBeNull();
    });
});

it('lets a forgotten password count as none, so a required factor can still be set up', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    everybodyNeedsMfa(true);
    recoverByUpstream($user, LoginMethod::Plex, 'plex', '4711');
    $user = $user->fresh();
    $identity = $user->identities()->where('method', 'plex')->sole();
    $this->actingAs($user);
    SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::NotProven, 'plex', identityId: (int) $identity->id)->store(session()->driver());
    app(UpstreamBootstrap::class)->rememberPlex(session()->driver(), $user, $identity, now()->toImmutable(), now()->toImmutable());

    expect(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::SetupTotp, session()->driver()))->toBe([ProofKind::UpstreamBootstrap]);
});

describe('the last way in', function () {
    it('counts neither a switched-off way nor the unproven new one while there are others', function () {
        [$user] = accountWithWays();
        $guard = app(LoginMethodGuard::class);
        app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
        expect($guard->methods($user))->toBe(3);

        recoverByPassword($user);
        // Noted and not yet proven: the new password does not count beside the passkey and the link.
        withConfirmedTotp($user->fresh());
        $user->fresh()?->forceFill(['recovery_pending' => ['way' => 'password', 'id' => null]])->save();
        expect($guard->methods($user))->toBe(2);
        // Switched off, a passkey is none either.
        DB::table('passkeys')->where('user_id', $user->id)->update(['disabled_at' => now()]);
        $user->fresh()?->forceFill(['recovery_pending' => null])->save();
        DB::table('identities')->where('user_id', $user->id)->delete();
        expect($guard->methods($user))->toBe(1);
    });

    it('lets a method be switched off under a waiting note, and keeps the older ways of the holder protected', function () {
        config(['app.url' => 'https://tesserarr.example.org']);
        enableHeaderAuth();
        $guard = app(LoginMethodGuard::class);
        $operator = User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'op']);
        headerAccount('portal-op', $operator);
        $identity = (int) $operator->identities()->where('method', 'header')->value('id');
        $operator->forceFill(['recovery_pending' => ['way' => 'identity', 'id' => $identity]])->save();
        $off = fn (LoginMethod $method) => fn () => app(Settings::class)->set(LoginMethodSettings::key($method), false, Actor::cli('test'));

        // The only older way is the password: switching that off is refused, although the new way could sign in.
        expect(fn () => $guard->assertNoneLockedOut('password', null, $off(LoginMethod::Password)))->toThrow(SignInMethodsInUse::class)
            ->and($guard->methods($operator))->toBe(1);
        // The waiting way itself can go: the older one stays.
        $guard->assertNoneLockedOut('header', null, $off(LoginMethod::Header));

        expect(app(LoginMethodSettings::class)->enabled(LoginMethod::Header))->toBeFalse()
            ->and($guard->methods($operator))->toBe(1);
    });

    it('does not treat a note about a way the account no longer has as anything', function () {
        $operator = User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'op']);
        $operator->forceFill(['recovery_pending' => ['way' => 'identity', 'id' => 999999]])->save();
        // A holder of the method that gets switched off, so the guard looks at this account.
        $operator->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '1', 'email' => null]);
        $guard = app(LoginMethodGuard::class);
        app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));

        // The password still works: switching another method off is not refused.
        $guard->assertNoneLockedOut('plex', null, fn () => app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test')));

        expect($guard->methods($operator))->toBe(1)
            ->and(app(LoginMethodSettings::class)->enabled(LoginMethod::Plex))->toBeFalse();
    });

    it('does not let password or passkey sign-in be switched off while it is the last way of an operator', function (LoginMethod $method) {
        $operator = User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'op', 'password' => $method === LoginMethod::Password ? 'password' : null]);
        $operator->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '1', 'email' => null, 'disabled_at' => now()]);
        DB::table('identities')->where('user_id', $operator->id)->update(['disabled_at' => now()]);
        app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
        if ($method === LoginMethod::Passkey) {
            $operator->passkeys()->create(['name' => 'Key', 'credential_id' => 'b3BlcmF0b3I', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
        }

        expect(fn () => app(LoginMethodGuard::class)->assertNoneLockedOut($method->value, null, fn () => app(Settings::class)->set(LoginMethodSettings::key($method), false, Actor::cli('test'))))
            ->toThrow(SignInMethodsInUse::class)
            ->and(app(LoginMethodSettings::class)->enabled($method))->toBeTrue();
    })->with([LoginMethod::Password, LoginMethod::Passkey]);
});

describe('the holder', function () {
    function confirmedPost(User $user, string $method, string $uri)
    {
        return test()->actingAs($user->fresh())->withSession([
            SignInEpoch::SESSION_KEY => (int) $user->fresh()?->sign_in_epoch,
            ...confirmedFor($user, SecurityAction::AllowSignIn),
        ])->{$method}($uri);
    }

    it('allows one way again, removes the others, and then closes the notice', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
        recoverByUpstream($user);
        $plex = (int) $user->identities()->where('method', 'plex')->value('id');

        $this->actingAs($user->fresh())->withSession([SignInEpoch::SESSION_KEY => (int) $user->fresh()?->sign_in_epoch])
            ->post("/account/switched-off/identity/{$plex}")->assertSessionHasErrors('confirmation');
        confirmedPost($user, 'post', "/account/switched-off/identity/{$plex}")->assertSessionHasNoErrors();
        expect(switchedOff($user))->toBe(['password']);
        // What is not switched off is not removed here.
        confirmedPost($user, 'delete', "/account/switched-off/identity/{$plex}")->assertNotFound();
        $this->actingAs($user->fresh())->post('/account/recovery-reviewed')->assertStatus(409);

        confirmedPost($user, 'delete', '/account/switched-off/password')->assertSessionHasNoErrors();
        expect($user->fresh()?->password)->toBeNull();
        $this->actingAs($user->fresh())->get('/account')->assertOk();
        $this->actingAs($user->fresh())->post('/account/recovery-reviewed')->assertRedirect();
        expect($user->fresh()?->recovery_review_at)->toBeNull();
    });

    it('offers an account without a second factor the confirmation it would set one up with', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);

        expect(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::AllowSignIn))->toBe([ProofKind::PasswordBootstrap])
            ->and(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::LinkIdentity))->toBe([]);
        withConfirmedTotp($user);
        expect(app(ConfirmationProofs::class)->kindsFor($user->fresh(), SecurityAction::AllowSignIn))->toBe([ProofKind::Totp]);
    });

    it('tells the operator how many ways a recovery link switches off', function () {
        [$user] = accountWithWays();

        expect(app(DisabledSignIns::class)->count($user))->toBe(3);
        $this->artisan('tesserarr:invite:recovery', ['username' => 'kim'])->expectsOutputToContain('(3:')->assertSuccessful();
    });

    it('notes when a linked sign-in was last used', function () {
        config(['app.url' => 'https://tesserarr.example.org']);
        fakePlex();
        enablePlex();
        $user = plexAccount(4711);

        plexSignIn();

        expect(DB::table('identities')->where('user_id', $user->id)->value('last_used_at'))->not->toBeNull();
    });
});

describe('shown as what it is', function () {
    it('counts and shows a switched-off way as switched off, on the own page and the operator pages', function () {
        [$user] = accountWithWays();
        app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
        DB::table('passkeys')->where('user_id', $user->id)->update(['disabled_at' => now()]);
        DB::table('identities')->where('user_id', $user->id)->update(['disabled_at' => now()]);
        $user->forceFill(['password_disabled_at' => now()])->save();
        $this->actingAs($user->fresh());

        $this->get('/account')->assertOk()->assertInertia(fn ($page) => $page
            ->where('ways.password', false)->where('ways.password_off', true)
            ->where('ways.passkeys', 0)->where('ways.passkeys_off', 1)
            ->where('ways.identities.0.off', true)->where('ways.identities.0.usable', false)
            ->where('identities.0.off', true)
            ->where('security.passkey_list.0.off', true)
            // As a second factor the passkey counts on.
            ->where('security.passkeys', 1));
        $this->actingAs(User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'zz-operator']));
        $this->get('/users')->assertOk()->assertInertia(fn ($page) => $page->where('users.0.identities.0.off', true));
        $this->get("/users/{$user->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('account.password', false)->where('account.password_off', true)
            ->where('identities.0.off', true)->where('identities.0.usable', false)
            ->where('mfa.passkeys.0.off', true)
            ->where('mfa.waiting', false));
    });

    it('does not point a paused sign-in to a switched-off passkey', function () {
        Mail::fake();
        $user = User::factory()->withConfirmedEmail('kim@example.org')->create(['username' => 'kim']);
        registerPasskeyFor($user);
        DB::table('passkeys')->where('user_id', $user->id)->update(['disabled_at' => now()]);

        app(SignInPausedNotice::class)->send($user->fresh(), CarbonImmutable::now()->addHour());

        Mail::assertQueued(SignInPausedMail::class, fn (SignInPausedMail $mail) => $mail->hasPasskey === false);
    });
});

it('switches the others off as soon as the new way signs in, where no factor is left to prove', function (bool $required) {
    [$user] = accountWithWays();
    withConfirmedTotp($user);
    if ($required) {
        everybodyNeedsMfa(true);
    }
    recoverByPassword($user);
    expect(switchedOff($user))->toBe([]);
    // The operator resets the factors while the recovery waits.
    $user->passkeys()->delete();
    $user->fresh()?->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    DB::table('identities')->where('user_id', $user->id)->where('method', 'plex')->update(['disabled_at' => null]);

    passwordLogin(NEW_PASSWORD);
    $this->get('/account');

    expect($user->fresh()?->recovery_pending)->toBeNull()
        ->and(switchedOff($user))->toBe(['identity']);
})->with([false, true]);

it('ends the session that proved the new way when the account changes right after the switching off', function () {
    [$user] = accountWithWays();
    recoverByUpstream($user, LoginMethod::Plex, 'plex-new', 'new');
    $user = $user->fresh();
    $new = (int) $user->identities()->where('provider_key', 'plex-new')->value('id');
    $level = DB::transactionLevel();
    $changed = false;
    Event::listen(TransactionCommitted::class, function () use ($user, $level, &$changed): void {
        if (! $changed && DB::transactionLevel() === $level) {
            $changed = true;
            DB::table('users')->where('id', $user->id)->increment('sign_in_epoch');
        }
    });

    app(DisabledSignIns::class)->proved($user, SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex', identityId: $new)->withSecondFactor(), session()->driver());

    expect($changed)->toBeTrue()
        ->and(SignInEpoch::outdated(session()->driver(), $user))->toBeTrue();
});

/** An account with an authenticator app and a Plex link whose password a recovery set, waiting for the factor. */
function accountWaitingForThePassword(): array
{
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
    $secret = withConfirmedTotp($user);
    recoverByPassword($user);

    return [$user->fresh(), $secret];
}

/** A signed-in request of $user that passed the door with its factor, with a fresh confirmation for the answer. */
function answering(User $user, string $answer)
{
    signedInAnotherWay($user);

    return test()->withSession(confirmedFor($user, SecurityAction::AnswerRecovery))->post("/account/recovery/{$answer}");
}

/** A signed-in session that did not use the password, its second factor proven. */
function signedInAnotherWay(User $user): void
{
    test()->actingAs($user->fresh());
    SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex', identityId: 0)->withSecondFactor()->store(session()->driver());
}

describe('the holder answers for a waiting way', function () {
    it('removes the new password with "that was not me", and ends everything else but this session', function () {
        [$user] = accountWaitingForThePassword();
        app(TokenIssuer::class)->issue($user, Actor::user($user), 'script', [Permission::CatalogBrowse]);
        $epoch = $user->fresh()?->sign_in_epoch;

        answering($user, 'reject')->assertSessionHasNoErrors();

        $after = $user->fresh();
        expect($after?->password)->toBeNull()
            ->and($after?->recovery_pending)->toBeNull()
            ->and(switchedOff($user))->toBe([])
            ->and($user->identities()->where('method', 'plex')->exists())->toBeTrue()
            ->and($user->tokens()->count())->toBe(0)
            ->and($after?->sign_in_epoch)->toBeGreaterThan($epoch)
            ->and(DB::table('audit_entries')->where('action', 'user.recovery_rejected')->count())->toBe(1);
        $this->get('/account')->assertOk();
    });

    it('removes a new linked sign-in the same way', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        withConfirmedTotp($user);
        recoverByUpstream($user, LoginMethod::Plex, 'plex-new', 'new');

        answering($user, 'reject')->assertSessionHasNoErrors();

        expect($user->identities()->where('provider_key', 'plex-new')->exists())->toBeFalse()
            ->and($user->fresh()?->hasPassword())->toBeTrue()
            ->and($user->fresh()?->recovery_pending)->toBeNull();
    });

    it('keeps the new way where nothing else would be left', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        withConfirmedTotp($user);
        recoverByPassword($user);
        $epoch = $user->fresh()?->sign_in_epoch;

        answering($user, 'reject')->assertSessionHasErrors(['recovery' => __('account.recovery.reject_last')]);

        expect($user->fresh()?->password)->not->toBeNull()
            ->and($user->fresh()?->recovery_pending)->not->toBeNull()
            ->and($user->fresh()?->sign_in_epoch)->toBe($epoch)
            ->and(DB::table('audit_entries')->where('action', 'user.recovery_rejected')->count())->toBe(0);
    });

    it('tells the holder at the confirmed address which new way was thrown away, without a link', function () {
        Mail::fake();
        app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
        [$user] = accountWaitingForThePassword();
        $user->forceFill(['email' => 'sam@example.invalid', 'email_bidx' => 'bidx-sam', 'email_confirmed_at' => now()])->save();

        answering($user, 'reject')->assertSessionHasNoErrors();

        Mail::assertQueued(RecoveryRejectedMail::class, fn (RecoveryRejectedMail $mail) => $mail->hasTo('sam@example.invalid')
            && $mail->method === 'password' && $mail->accountId === $user->id && $mail->keySupplied);
        $text = (new RecoveryRejectedMail('kim', 'Tesserarr', '2026-12-31 10:00 UTC', 'password'))->render();
        expect($text)->toContain('kim')->toContain('2026-12-31 10:00 UTC')->not->toContain('http');
    });

    it('says so in the log where the holder cannot be told', function () {
        Mail::fake();
        [$user] = accountWaitingForThePassword();

        answering($user, 'reject')->assertSessionHasNoErrors();

        Mail::assertNotQueued(RecoveryRejectedMail::class);
        expect(AuditEntry::query()->where('action', 'mail.account_failed')->get()->map(fn (AuditEntry $entry) => $entry->context)->all())
            ->toContain(['kind' => 'recovery_rejected', 'reason' => 'no_address']);
    });

    it('queues no mail for a rejection that is refused', function () {
        Mail::fake();
        app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        withConfirmedTotp($user);
        recoverByPassword($user);
        $user->forceFill(['email' => 'sam@example.invalid', 'email_bidx' => 'bidx-sam', 'email_confirmed_at' => now()])->save();
        Mail::fake();

        answering($user, 'reject')->assertSessionHasErrors(['recovery' => __('account.recovery.reject_last')]);

        Mail::assertNotQueued(RecoveryRejectedMail::class);
    });

    it('keeps no session past a switching off that was rolled back', function () {
        [$user] = accountWaitingForThePassword();
        $context = SessionAuthContext::password($user->fresh())->withSecondFactor();
        $session = session()->driver();
        $session->put(SignInEpoch::SESSION_KEY, (int) $user->sign_in_epoch);

        try {
            DB::transaction(function () use ($user, $context, $session): void {
                app(DisabledSignIns::class)->proved($user->fresh(), $context, $session);

                throw new RuntimeException('the commit fails');
            });
        } catch (RuntimeException) {
            // Rolled back: the account keeps its number and its ways.
        }
        $user->refresh();
        SignInEpoch::raise($user);

        expect($user->fresh()?->recovery_pending)->not->toBeNull()
            ->and(SignInEpoch::outdated($session, $user))->toBeTrue();
    });

    it('needs a fresh confirmation by a factor the account has', function () {
        [$user] = accountWaitingForThePassword();

        $this->actingAs($user)->post('/account/recovery/reject')->assertSessionHasErrors('confirmation');
        expect($user->fresh()?->password)->not->toBeNull()
            ->and(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::AnswerRecovery))->toBe([ProofKind::Totp]);
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        expect(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::AnswerRecovery))->toBe([]);
    });

    it('leaves the note to the holder where the session did not sign in with the new way', function () {
        [$user] = accountWaitingForThePassword();
        $plex = (int) $user->identities()->where('method', 'plex')->value('id');

        $this->actingAs($user);
        SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex', identityId: $plex)->withSecondFactor()->store(session()->driver());
        $this->get('/account')->assertOk();

        expect($user->fresh()?->recovery_pending)->not->toBeNull()
            ->and(switchedOff($user))->toBe([]);
    });

    it('settles the note for a session that signed in with the new way, without an answer', function () {
        [$user] = accountWaitingForThePassword();

        $this->actingAs($user)->get('/account')->assertOk();

        expect($user->fresh()?->recovery_pending)->toBeNull()
            ->and(switchedOff($user))->toBe(['identity']);
    });

    it('answers nothing where nothing waits', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        withConfirmedTotp($user);

        answering($user, 'reject')->assertSessionHasErrors(['recovery' => __('account.recovery.nothing_waits')]);
    });

    it('does not let the last factor go while a way waits, whatever the account needs', function (string $factor) {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
        if ($factor === 'passkey') {
            registerPasskeyFor($user);
        } else {
            withConfirmedTotp($user);
        }
        recoverByPassword($user);
        $remove = function () use ($user, $factor) {
            $action = $factor === 'passkey' ? SecurityAction::RemovePasskey : SecurityAction::RemoveTotp;
            $uri = $factor === 'passkey' ? '/user/passkeys/'.$user->passkeys()->value('id') : '/user/two-factor-authentication';

            signedInAnotherWay($user);

            return $this->withSession(confirmedFor($user, $action))->deleteJson($uri);
        };

        $remove()->assertStatus(422)->assertJson(['error' => 'recovery_waiting']);
        expect(app(MfaPolicy::class)->hasSecondFactor($user->fresh()))->toBeTrue();

        // Answered, the factor may go like any factor nobody needs.
        app(DisabledSignIns::class)->forgetPending($user->fresh());
        $remove()->assertSuccessful();
        expect(app(MfaPolicy::class)->hasSecondFactor($user->fresh()))->toBeFalse();
    })->with(['totp', 'passkey']);

    it('keeps the account\'s "remember me" when a session the change ended comes by', function () {
        [$user, $secret] = accountWaitingForThePassword();
        $name = Auth::guard('web')->getRecallerName();
        $this->post(route('login.store'), ['login' => 'kim', 'password' => NEW_PASSWORD, 'remember' => true]);
        $chosen = $this->post(route('two-factor.login.store'), ['code' => totpCode($secret)])->getCookie($name)?->getValue();
        $this->withCookie($name, (string) $chosen)->get('/account')->assertOk();
        $token = $user->fresh()?->getRememberToken();

        // Another device, signed in before the change: its own browser, whose session holds the old number. (No
        // sign-out here: that would replace the token by itself.)
        Auth::forgetGuards();
        session()->flush();
        $this->defaultCookies = [];
        $this->actingAs($user->fresh())->withSession([SignInEpoch::SESSION_KEY => 1])->get('/account')->assertRedirect(route('login'));

        expect($token)->not->toBeNull()->not->toBe('')
            ->and($user->fresh()?->getRememberToken())->toBe($token);
    });

    it('keeps "remember me" working after "that was not me" removed the password', function () {
        [$user] = accountWaitingForThePassword();
        $user->forceFill(['password' => null])->save();
        $user->forceFill(['password' => Hash::make(NEW_PASSWORD), 'remember_token' => str_repeat('r', 60)])->save();
        $guard = Auth::guard('web');
        $name = $guard->getRecallerName();

        signedInAnotherWay($user);
        $cookie = $user->id.'|'.str_repeat('r', 60).'|'.$guard->hashPasswordForCookie($user->fresh()?->password);
        $new = $this->withSession(confirmedFor($user, SecurityAction::AnswerRecovery))->withCookie($name, $cookie)
            ->post('/account/recovery/reject')->assertSessionHasNoErrors()->getCookie($name)?->getValue();
        expect($user->fresh()?->password)->toBeNull()->and($new)->not->toBeNull()->not->toBe($cookie);

        // The browser is restarted: only the new cookie is left.
        Auth::forgetGuards();
        session()->flush();
        $this->defaultCookies = [];
        $this->withCookie($name, (string) $new)->get('/account')->assertRedirect(route('mfa.challenge'));

        expect(Auth::guard('web')->id())->toBe($user->id);
    });

    it('keeps "remember me" for the session that proved the new way, only where it was chosen', function (bool $remember) {
        [$user, $secret] = accountWaitingForThePassword();
        $name = Auth::guard('web')->getRecallerName();

        $this->post(route('login.store'), ['login' => 'kim', 'password' => NEW_PASSWORD, 'remember' => $remember]);
        $signedIn = $this->post(route('two-factor.login.store'), ['code' => totpCode($secret)]);
        $chosen = $signedIn->getCookie($name)?->getValue();
        expect($chosen !== null)->toBe($remember);
        $response = ($chosen === null ? $this : $this->withCookie($name, $chosen))->get('/account')->assertOk();

        $token = $user->fresh()?->getRememberToken();
        expect($user->fresh()?->recovery_pending)->toBeNull()
            ->and($token !== null && $token !== '')->toBe($remember)
            ->and(explode('|', (string) $response->getCookie($name)?->getValue())[1] ?? null)->toBe($remember ? $token : null);
    })->with([true, false]);
});

/** Redeems the recovery link with the token $token with a new password, the second factor acknowledged. */
function redeemWithPassword(User $user, string $token): void
{
    $invitations = app(InvitationService::class);
    $reservation = $invitations->reserve($token, '192.0.2.2');
    $claim = new IdentityClaim(LoginMethod::Password, 'local', (string) $user->id);
    $invitations->complete($reservation, $claim, FirstFactor::password(NEW_PASSWORD), '192.0.2.2', factorAcknowledged: true);
}

describe('somebody else with a way and a factor of their own', function () {
    it('throws every new password away until the operator has reset the factors first', function () {
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        [$user] = accountWaitingForThePassword();

        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();
        recoverByPassword($user->fresh());
        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();
        expect($user->fresh()?->password)->toBeNull();

        $this->actingAs($operator)->get("/users/{$user->id}")->assertInertia(fn ($page) => $page
            ->where('account.recovery_rejected_at', fn ($at) => is_string($at)));

        // The way out: the factors first, then the link.
        $issued = app(FactorReset::class)->reset($operator, $user->fresh(), 'all', null);
        leave();
        redeemWithPassword($user->fresh(), $issued->plainToken);

        expect($user->fresh()?->recovery_pending)->toBeNull()
            ->and($user->fresh()?->hasPassword())->toBeTrue()
            ->and(switchedOff($user))->toBe(['identity'])
            ->and(app(MfaPolicy::class)->hasSecondFactor($user->fresh()))->toBeFalse();
        passwordLogin(NEW_PASSWORD)->assertSessionHasNoErrors();
    });

    it('cannot answer a recovery that set up a new passkey through the link', function () {
        [$user] = accountWaitingForThePassword();
        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();

        $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user->fresh());
        $this->post('/invite/reserve', ['token' => $issued->plainToken])->assertRedirect();
        $id = (int) $issued->invitation->getKey();
        $options = $this->getJson(route('invite.passkey-options', $id))->assertOk()->json('options');
        $this->postJson(route('invite.passkey', $id), ['name' => 'New key', 'credential' => (new VirtualAuthenticator)->register($options)])->assertOk();

        expect($user->fresh()?->recovery_pending)->toBeNull()
            ->and(switchedOff($user))->toBe(['identity']);
    });

    it('advises the factor reset only while it is still to be done', function () {
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        [$user] = accountWaitingForThePassword();
        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();
        // Set up before the rejection, as the advice reads it.
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Key', 'credential_id' => 'b3duLWtleQ', 'credential' => [], 'created_at' => now()->subDay()]);
        $advised = fn (bool $still) => $this->actingAs($operator)->get("/users/{$user->id}")->assertInertia(fn ($page) => $page
            ->where('account.recovery_rejected_at', fn ($at) => is_string($at))->where('account.recovery_reset_advised', $still));
        $advised(true);

        // One factor of that time is left: still to be done.
        $this->travel(1)->minutes();
        app(FactorReset::class)->reset($operator, $user->fresh(), 'totp', null);
        $advised(true);

        // All of them reset, and a factor set up long after.
        $this->travel(1)->minutes();
        app(FactorReset::class)->reset($operator, $user->fresh(), 'all', null);
        $advised(false);
        $this->travel(30)->days();
        $user->fresh()?->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $advised(false);
    });

    it('advises no reset once a later recovery was taken', function () {
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        [$user] = accountWaitingForThePassword();
        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();

        $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user->fresh());
        $this->post('/invite/reserve', ['token' => $issued->plainToken])->assertRedirect();
        $id = (int) $issued->invitation->getKey();
        $options = $this->getJson(route('invite.passkey-options', $id))->assertOk()->json('options');
        $this->postJson(route('invite.passkey', $id), ['name' => 'New key', 'credential' => (new VirtualAuthenticator)->register($options)])->assertOk();
        leave();

        $this->actingAs($operator)->get("/users/{$user->id}")->assertInertia(fn ($page) => $page
            ->where('account.recovery_rejected_at', fn ($at) => is_string($at))->where('account.recovery_reset_advised', false));
    });

    it('keeps the advice while a later recovery only waits and its password is replaced', function () {
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        [$user] = accountWaitingForThePassword();
        answering($user, 'reject')->assertSessionHasNoErrors();
        leave();
        // A second recovery: its password waits for the factor. It is then replaced from a session of another way,
        // which ends the waiting without anybody having taken the recovery.
        recoverByPassword($user->fresh());
        signedInAnotherWay($user);
        $this->withSession(confirmedFor($user, SecurityAction::ChangePassword))->put('/settings/password', [
            'current_password' => NEW_PASSWORD,
            'password' => 'another-'.NEW_PASSWORD,
            'password_confirmation' => 'another-'.NEW_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect();
        leave();
        expect($user->fresh()?->recovery_pending)->toBeNull();

        $this->actingAs($operator)->get("/users/{$user->id}")->assertInertia(fn ($page) => $page
            ->where('account.recovery_rejected_at', fn ($at) => is_string($at))->where('account.recovery_reset_advised', true));
    });

    it('shows no rejection where there was none', function () {
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        [$user] = accountWaitingForThePassword();
        leave();

        $this->actingAs($operator)->get("/users/{$user->id}")->assertInertia(fn ($page) => $page
            ->where('account.recovery_rejected_at', null));
    });
});

describe('where the holder is reached, while a recovery waits', function () {
    beforeEach(function () {
        Mail::fake();
        app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    });

    /** $user signed in another way, factor proven, confirmed for $action. */
    function asHolder(User $user, SecurityAction $action)
    {
        signedInAnotherWay($user);

        return test()->withSession(confirmedFor($user, $action));
    }

    it('keeps the PGP key', function () {
        [$user] = accountWaitingForThePassword();
        [$key] = TestKeys::pair();
        $user->forceFill(['pgp_public_key' => $key])->save();
        $message = ['pgp_public_key' => __('account.recovery.contact_locked')];

        asHolder($user, SecurityAction::PgpKey)->put('/account/pgp-key', ['pgp_public_key' => $key])->assertSessionHasErrors($message);
        asHolder($user, SecurityAction::PgpKey)->delete('/account/pgp-key')->assertSessionHasErrors($message);

        expect($user->fresh()?->pgp_public_key)->toBe($key)
            ->and(DB::table('audit_entries')->whereIn('action', ['user.pgp_key_set', 'user.pgp_key_removed'])->count())->toBe(0);

        app(DisabledSignIns::class)->forgetPending($user->fresh());
        asHolder($user, SecurityAction::PgpKey)->delete('/account/pgp-key')->assertSessionHasNoErrors();
        expect($user->fresh()?->pgp_public_key)->toBeNull();
    });

    it('keeps the hold on mail without a key', function () {
        [$user] = accountWaitingForThePassword();
        $user->forceFill(['mail_held_at' => now()])->save();

        asHolder($user, SecurityAction::PgpKey)->delete('/account/pgp-key/hold')
            ->assertSessionHasErrors(['pgp_public_key' => __('account.recovery.contact_locked')]);

        expect($user->fresh()?->mail_held_at)->not->toBeNull();
    });

    it('keeps the address, the holder neither changes it nor sends a waiting one its link again', function () {
        [$user] = accountWaitingForThePassword();
        $message = ['email' => __('account.email.disabled.recovery_waiting')];

        asHolder($user, SecurityAction::ChangeEmail)->put('/account/email', ['email' => 'else@example.invalid'])->assertSessionHasErrors($message);
        expect($user->fresh()?->pending_email)->toBeNull();

        // An operator may still enter one; the holder's page sends no further link for it.
        $operator = User::factory()->operator()->create(['username' => 'alex']);
        app(EmailConfirmation::class)->request($user->fresh(), 'kim@example.invalid', Actor::user($operator));
        asHolder($user, SecurityAction::ChangeEmail)->post('/account/email/resend')->assertSessionHasErrors($message);

        expect(DB::table('email_confirmations')->where('user_id', $user->id)->count())->toBe(1);
    });

    it('ends an address change begun before the recovery, so its link confirms nothing afterwards', function () {
        app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        withConfirmedTotp($user);
        app(EmailConfirmation::class)->request($user, 'else@example.invalid', Actor::user($user));
        $link = null;
        Mail::assertQueued(ConfirmEmailMail::class, function (ConfirmEmailMail $mail) use (&$link) {
            $link = $mail->url;

            return true;
        });

        recoverByPassword($user->fresh());
        leave();
        $this->post('/email/confirm', ['token' => substr((string) $link, (int) strpos((string) $link, '#') + 1)])
            ->assertSessionHasErrors('token');

        expect($user->fresh()?->recovery_pending)->not->toBeNull()
            ->and($user->fresh()?->email)->toBeNull();
    });
});

describe('the authenticator app and the last way in', function () {
    it('stays where the only way left waits for an own factor', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', 'password' => null]);
        $identity = $user->identities()->create(['method' => 'oidc', 'provider_key' => oidcProvider()->key(), 'subject' => 'linked', 'email' => null]);
        $identity->forceFill(['requires_own_factor' => true])->save();
        withConfirmedTotp($user);

        $this->actingAs($user);
        SessionAuthContext::upstream($user, LoginMethod::Oidc, MfaEvidence::Proven, 'x', identityId: (int) $identity->id)->withSecondFactor()->store(session()->driver());
        $this->withSession(confirmedFor($user, SecurityAction::RemoveTotp))->deleteJson('/user/two-factor-authentication')
            ->assertStatus(422)->assertJson(['error' => 'last_login_method']);

        expect($user->fresh()?->two_factor_confirmed_at)->not->toBeNull()
            ->and(DB::table('audit_entries')->where('action', 'user.totp_removed')->count())->toBe(0);
    });
});

describe('a redemption the sign-in would refuse', function () {
    /** An account with a password, and an identity bound by auto-link whose own factor is gone. */
    function accountWithAnUnprovenLink(): array
    {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $identity = $user->identities()->create(['method' => 'oidc', 'provider_key' => oidcProvider()->key(), 'subject' => 'linked', 'email' => null]);
        $identity->forceFill(['requires_own_factor' => true])->save();

        return [$user, $identity];
    }

    it('uses nothing up and changes nothing', function () {
        [$user, $linked] = accountWithAnUnprovenLink();
        $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
        $claim = new IdentityClaim(LoginMethod::Oidc, $linked->provider_key, 'linked');
        $epoch = $user->fresh()?->sign_in_epoch;

        expect(fn () => app(InvitationService::class)->redeem($issued->plainToken, $claim, '192.0.2.2'))
            ->toThrow(fn (InvitationNotRedeemable $refused) => expect($refused->reason)->toBe(InvitationNotRedeemable::OWN_FACTOR_MISSING));

        expect(app(InvitationService::class)->find($issued->plainToken))->not->toBeNull()
            ->and(switchedOff($user))->toBe([])
            ->and($user->fresh()?->sign_in_epoch)->toBe($epoch)
            ->and($user->fresh()?->recovery_review_at)->toBeNull();
    });

    it('refuses a password for a sign-in method that is switched off by now', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
        $invitations = app(InvitationService::class);
        $issued = $invitations->issue(Actor::console(), InvitationKind::Recovery, $user);
        $reservation = $invitations->reserve($issued->plainToken, '192.0.2.2');
        app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::cli('test'));

        expect(fn () => $invitations->complete($reservation, new IdentityClaim(LoginMethod::Password, 'local', (string) $user->id), FirstFactor::password(NEW_PASSWORD), '192.0.2.2'))
            ->toThrow(fn (InvitationNotRedeemable $refused) => expect($refused->reason)->toBe(InvitationNotRedeemable::METHOD_OFF));
        expect($invitations->find($issued->plainToken))->not->toBeNull()
            ->and(Hash::check('password', (string) $user->fresh()?->password))->toBeTrue();
    });

    it('counts a link that waits for a factor the account lacks as no way in', function () {
        [$user] = accountWithAnUnprovenLink();
        $guard = app(LoginMethodGuard::class);

        expect($guard->methods($user))->toBe(1)
            // The password is the only way: switching it off is refused.
            ->and(fn () => $guard->assertNoneLockedOut('password', null, fn () => app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::cli('test'))))
            ->toThrow(SignInMethodsInUse::class);
        withConfirmedTotp($user);
        expect($guard->methods($user))->toBe(2);
    });

    it('lets a method be switched off although an account had no way in before', function () {
        config(['app.url' => 'https://tesserarr.example.org']);
        fakePlex();
        enablePlex();
        $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', 'password' => null]);
        $identity = $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => '4711', 'email' => null]);
        $identity->forceFill(['requires_own_factor' => true])->save();
        $guard = app(LoginMethodGuard::class);
        expect($guard->methods($user))->toBe(0);

        $guard->assertNoneLockedOut('plex', null, fn () => app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Plex), false, Actor::cli('test')));

        expect(app(LoginMethodSettings::class)->enabled(LoginMethod::Plex))->toBeFalse();
    });
});

// Every way of signing in asks the one place.
it('has every sign-in ask DisabledSignIns', function (string $file, string $check) {
    expect((string) file_get_contents(base_path($file)))->toContain($check);
})->with([
    ['app/Identity/PasswordSignIn.php', '->disabled->password('],
    ['app/Providers/FortifyServiceProvider.php', 'DisabledSignIns::class)->passkey('],
    ['app/Identity/Oidc/OidcSignIn.php', '->disabled->identity('],
    ['app/Identity/Plex/PlexSignIn.php', '->disabled->identity('],
    ['app/Identity/Header/HeaderSignIn.php', '->disabled->identity('],
    ['app/Invitations/InvitationService.php', 'DisabledSignIns::class)->identity('],
]);
