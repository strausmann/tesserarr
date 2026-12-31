<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Middleware\SignOutLockedAccount;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LoginMethod;
use App\Mfa\ConfirmationProofs;
use App\Mfa\EnableTwoFactorWithoutFortifyCodes;
use App\Mfa\FactorReset;
use App\Mfa\LiveSession;
use App\Mfa\ProofKind;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use App\Tokens\TokenIssuer;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Tests\Support\Passkeys\VirtualAuthenticator;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/*
| A request that a factor reset overtook (S1/S2/I3 of the review of #276): the reset raised the sign-in epoch of the
| account and held its row; the request passed SignOutLockedAccount just before, and writes after the commit. Each way
| that gives a signed-in account a new access locks the row and checks the epoch under it (LiveSession). The tests put the
| session of the request one epoch behind the account, which is what that request sees after the reset: the middleware
| is behind it, the write is in front.
*/

/** $user as the signed-in account of a request whose session is one epoch behind (the reset has committed). */
function behindTheReset(User $user): void
{
    $session = new Store('old', new ArraySessionHandler(120));
    $session->start();
    SignInEpoch::remember($session, $user);
    DB::table('users')->where('id', $user->id)->update(['sign_in_epoch' => $user->sign_in_epoch + 1]);

    $request = Request::create('/', 'POST');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    // After the binding: it resets the resolver of the request to the guard.
    test()->actingAs($user);
}

it('ends a request with a session the reset ended, for every way that gives the account an access', function (string $way) {
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'live-'.$way]);
    app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
    $codes = DB::table('recovery_codes')->where('user_id', $user->id)->orderBy('code_hash')->pluck('code_hash')->all();
    $options = null;
    $credential = null;
    if ($way === 'passkey') {
        $authenticator = new VirtualAuthenticator;
        $this->actingAs($user);
        app(ConfirmationProofs::class)->issue(session()->driver(), $user, SecurityAction::AddPasskey, ProofKind::Passkey);
        $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
        $credential = WebAuthn::fromJson((string) json_encode($authenticator->register($options)), PublicKeyCredential::class);
        $serialized = session('passkey.registration_options');
        $options = WebAuthn::fromJson((string) $serialized, PublicKeyCredentialCreationOptions::class);
    }
    $user = User::query()->findOrFail($user->id);
    behindTheReset($user);

    $act = match ($way) {
        'passkey' => fn () => app(StorePasskey::class)($user, 'Phone', $credential, $options),
        'totp-setup' => fn () => app(EnableTwoFactorWithoutFortifyCodes::class)($user, true),
        'recovery-codes' => fn () => app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp'),
        'token' => fn () => app(TokenIssuer::class)->issue($user, Actor::user($user), 'live', [Permission::TokensManageOwn]),
        'email' => fn () => app(EmailConfirmation::class)->request($user, 'live@example.invalid', Actor::user($user)),
        'link' => function () use ($user): void {
            DB::table('link_intents')->insert(['user_id' => $user->id, 'session_id_hash' => hash('sha256', 'old'), 'target_method' => 'plex', 'target_provider_id' => null, 'token_hash' => hash('sha256', 'live'), 'expires_at' => now()->addMinutes(5)]);
            app(IdentityLinker::class)->link($user, LinkIntent::query()->where('user_id', $user->id)->sole(), new IdentityClaim(LoginMethod::Plex, 'plex', '9001'));
        },
    };

    expect($act)->toThrow(AuthenticationException::class);

    $row = DB::table('users')->where('id', $user->id)->first(['two_factor_pending_secret', 'pending_email_bidx']);
    expect($user->passkeys()->count())->toBe(0)
        ->and($row->two_factor_pending_secret)->toBeNull()
        ->and($row->pending_email_bidx)->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('identities')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('recovery_codes')->where('user_id', $user->id)->orderBy('code_hash')->pluck('code_hash')->all())->toBe($codes);
})->with(['passkey', 'totp-setup', 'recovery-codes', 'token', 'email', 'link']);

it('lets a request with a current session through, and one that is not the signed-in account', function () {
    $user = User::factory()->create();
    $session = new Store('now', new ArraySessionHandler(120));
    $session->start();
    SignInEpoch::remember($session, $user);
    $request = Request::create('/', 'POST');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    $this->actingAs($user);

    DB::transaction(fn () => LiveSession::lockAccount($user));

    // An operator acting on another account, a console, a redemption: no session of this account is in question.
    behindTheReset($user);
    $other = User::factory()->create();
    DB::transaction(fn () => LiveSession::lockAccount($other));

    expect(true)->toBeTrue();
});

// A restore of an older backup gives account numbers out again; a session store outlives it.
it('never lets a session of an earlier account with the same number fit a new one', function () {
    $make = function (array $with = []): User {
        $user = (new User)->forceFill($with + ['username' => 'sam', 'display_name' => 'Sam', 'password' => 'a-passphrase-for-tests']);
        $user->save();

        return $user;
    };
    $earlier = $make();
    $session = new Store('old', new ArraySessionHandler(120));
    $session->start();
    SignInEpoch::remember($session, $earlier);
    expect(SignInEpoch::outdated($session, $earlier))->toBeFalse();

    $earlier->delete();
    $new = $make(['id' => $earlier->id, 'username' => 'kim']);

    expect(SignInEpoch::outdated($session, $new))->toBeTrue()
        // A session without a number counts as 0, which no account the application creates has.
        ->and(SignInEpoch::outdated(new Store('none', new ArraySessionHandler(120)), $new))->toBeTrue();
});

it('discards an open address change with the reset, so its link is refused afterwards', function () {
    $operator = User::factory()->operator()->create();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $sam = User::factory()->create();
    registerPasskeyFor($sam);
    app(EmailConfirmation::class)->request($sam, 'sam-new@example.invalid', Actor::user($sam));
    $row = DB::table('email_confirmations')->where('user_id', $sam->id)->first();
    expect($row)->not->toBeNull();

    app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), 'passkey', (int) $sam->passkeys()->value('id'));

    expect(DB::table('users')->where('id', $sam->id)->value('pending_email_bidx'))->toBeNull()
        ->and(DB::table('email_confirmations')->where('user_id', $sam->id)->whereNull('used_at')->count())->toBe(0)
        ->and(DB::table('account_email_claims')->where('user_id', $sam->id)->count())->toBe(0);
});

it('ends a password change from a session the reset ended, and leaves the password alone', function () {
    $user = User::factory()->create(['password' => 'the-old-passphrase-for-tests']);
    $before = DB::table('users')->where('id', $user->id)->value('password');
    // The session was started before the reset: the middleware that ends it has already let the request in.
    DB::table('users')->where('id', $user->id)->update(['sign_in_epoch' => $user->sign_in_epoch + 1]);

    $this->withoutMiddleware(SignOutLockedAccount::class)
        ->actingAs($user)
        ->withSession([SignInEpoch::SESSION_KEY => 0] + confirmedFor($user, SecurityAction::ChangePassword))
        ->put(route('user-password.update'), [
            'current_password' => 'the-old-passphrase-for-tests',
            'password' => 'a-new-passphrase-for-tests',
            'password_confirmation' => 'a-new-passphrase-for-tests',
        ])->assertRedirect(route('login'));

    expect(DB::table('users')->where('id', $user->id)->value('password'))->toBe($before);
});
