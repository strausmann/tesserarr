<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Identity\Identity;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Mfa\ConfirmationProofs;
use App\Mfa\EnsureMfaSatisfied;
use App\Mfa\FactorReset;
use App\Mfa\FactorResetRefused;
use App\Mfa\MfaPolicy;
use App\Mfa\ProofKind;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Tests\Support\authGroupsOf;
use function Tests\Support\isPublicRoute;

/**
 * Every route of the session (pages and /api/v1/app) except the public ones,
 * each method but HEAD, with a real value for each route parameter (review
 * round 1, M3: also routes without `auth` middleware, such as
 * broadcasting/auth, and every method of a route).
 *
 * @return list<array{route: Route, method: string, uri: string}>
 */
function signedInSessionRoutes(User $user): array
{
    // A passkey of another account: route model binding runs before the door.
    $owner = User::factory()->create();
    $passkey = $owner->passkeys()->forceCreate(['user_id' => $owner->id, 'name' => 'Spare', 'credential_id' => 'spare-'.$owner->id, 'credential' => []]);
    $identity = Identity::query()->forceCreate(['user_id' => $owner->id, 'method' => 'plex', 'provider_key' => 'plex', 'subject' => 'enforcement-'.$owner->id]);
    $values = [
        'user' => (string) $user->id,
        'role' => (string) Role::findByName(Roles::OPERATOR, Roles::GUARD)->id,
        'token' => (string) $user->createToken('t')->accessToken->id,
        'invitation' => '1',
        'passkey' => (string) $passkey->getKey(),
        'action' => SecurityAction::AddPasskey->value,
        'provider' => '1',
        'identity' => (string) $identity->getKey(),
        'share' => '1',
        'grant' => '1',
        'satellite' => '1',
        'connection' => 'sonarr-hd',
        'kind' => 'sonarr',
        'pin' => '1',
        'step' => 'mail',
        'slug' => 'plex-main',
        'prefix' => '1',
        'way' => 'password',
        'id' => '1',
    ];
    $routes = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $groups = authGroupsOf($route);
        if (array_intersect(['web', 'session-api'], $groups) === [] || isPublicRoute($route)) {
            continue;
        }
        $uri = preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => $values[$m[1]] ?? throw new LogicException("no value for {{$m[1]}} in {$route->uri()}"), $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = ['route' => $route, 'method' => $method, 'uri' => '/'.ltrim((string) $uri, '/')];
        }
    }

    return $routes;
}

/** Calls every session route as $user (password only) and expects the door to $next everywhere outside $open. */
function assertDoorEverywhere(User $user, array $open, string $next): int
{
    $checked = 0;
    foreach (signedInSessionRoutes($user) as ['route' => $route, 'method' => $method, 'uri' => $uri]) {
        if (in_array($route->getName(), $open, true)) {
            continue;
        }
        test()->signedInWithPasswordOnly($user);
        if (in_array('session-api', authGroupsOf($route), true)) {
            $response = test()->withHeader('X-Requested-With', 'tesserarr')->json($method, $uri);
            expect($response->status())->toBe(403, "{$method} {$uri}")
                ->and($response->json('error'))->toBe('mfa_required', "{$method} {$uri}")
                ->and($response->json('next'))->toBe($next === 'mfa.enroll' ? 'enroll' : 'challenge');
        } else {
            $response = test()->call($method, $uri);
            expect($response->isRedirect(route($next)))->toBeTrue("{$method} {$uri} answered {$response->status()} ".($response->headers->get('Location') ?? ''));
        }
        $checked++;
        test()->flushSession();
        test()->flushHeaders();
    }

    return $checked;
}

it('blocks every session route except enrolment for a user who needs mfa and has none', function () {
    $auditViewer = accountWithCustomRole(Permission::AuditView);

    // The example of the plan: the audit log of an account with one administrative permission.
    $this->signedInWithPasswordOnly($auditViewer)->get('/audit')->assertRedirect(route('mfa.enroll'));
    $this->flushSession();

    // The inventory is not empty by accident.
    expect(assertDoorEverywhere($auditViewer, EnsureMfaSatisfied::ENROLMENT, 'mfa.enroll'))->toBeGreaterThan(60);
});

it('blocks every session route except the challenge for a user who has a factor but did not prove it', function () {
    $auditViewer = accountWithCustomRole(Permission::AuditView);
    withConfirmedTotp($auditViewer);

    expect(assertDoorEverywhere($auditViewer, EnsureMfaSatisfied::CHALLENGE, 'mfa.challenge'))->toBeGreaterThan(60);
});

it('blocks every session route except the challenge for an ordinary account with a voluntary factor', function (string $factor) {
    everybodyNeedsMfa(false);
    $friend = User::factory()->withRole(Roles::USER)->create();
    $factor === 'app'
        ? withConfirmedTotp($friend)
        : $friend->passkeys()->forceCreate(['user_id' => $friend->id, 'name' => 'Key', 'credential_id' => 'own-'.$friend->id, 'credential' => []]);

    expect(assertDoorEverywhere($friend, EnsureMfaSatisfied::CHALLENGE, 'mfa.challenge'))->toBeGreaterThan(60);
})->with(['app', 'passkey']);

it('lets the enrolment routes through for that user', function () {
    $auditViewer = accountWithCustomRole(Permission::AuditView);

    $this->signedInWithPasswordOnly($auditViewer)->get(route('mfa.enroll'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/MfaEnroll')->where('reason', 'administrative')->where('has_password', true));
    $this->getJson('/confirmation/setup_totp')->assertOk()->assertJsonPath('kinds', ['password_bootstrap']);
});

it('sends an account with a second factor but none in this session to the challenge', function () {
    $operator = User::factory()->operator()->create();
    withConfirmedTotp($operator);

    $this->signedInWithPasswordOnly($operator)->get('/users')->assertRedirect(route('mfa.challenge'));
    $this->get(route('mfa.challenge'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/MfaChallenge')->where('mode', 'session')->where('ways', ['totp']));
    // The way to set one up is closed: the account has one.
    $this->get(route('mfa.enroll'))->assertRedirect(route('mfa.challenge'));
});

it('lets a plain user without a second factor through while the global switch is off', function () {
    everybodyNeedsMfa(false);
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->signedInWithPasswordOnly($friend)->get('/account')->assertOk();
});

it('holds a plain user at the door once the global switch is on', function () {
    everybodyNeedsMfa(true);
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->signedInWithPasswordOnly($friend)->get('/account')->assertRedirect(route('mfa.enroll'));
    $this->get(route('mfa.enroll'))->assertInertia(fn (Assert $page) => $page->where('reason', 'everybody'));
});

it('proves the factor of a session with a totp code and goes on where it was sent from', function () {
    $operator = User::factory()->operator()->create();
    $secret = withConfirmedTotp($operator);

    $this->signedInWithPasswordOnly($operator)->get('/users')->assertRedirect(route('mfa.challenge'));
    $this->post(route('mfa.challenge.totp'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->post(route('mfa.challenge.totp'), ['code' => totpCode($secret)])->assertRedirect('/users');

    $this->get('/users')->assertOk();
    expect(SessionAuthContext::of(session()->driver(), $operator)?->secondFactorAt)->not->toBeNull();
});

// Review round 1, M2: Fortify's provider remembers a used code for its window, across both challenges.
it('refuses a totp code at the challenge of a session that was used at the sign-in already', function () {
    $operator = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    $secret = withConfirmedTotp($operator);
    $code = totpCode($secret);

    $this->post(route('login.store'), ['login' => $operator->username, 'password' => 'correct-horse-battery'])->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['code' => $code])->assertRedirect();
    $this->post(route('logout'));

    $this->signedInWithPasswordOnly($operator)->post(route('mfa.challenge.totp'), ['code' => $code])->assertSessionHasErrors('code');
    $this->get('/users')->assertRedirect(route('mfa.challenge'));
});

it('proves the factor of a session with a recovery code, once per code, and logs it', function () {
    $operator = User::factory()->operator()->create();
    withConfirmedTotp($operator);
    $codes = app(RecoveryCodes::class)->regenerate($operator, 'totp', 'totp');

    $this->signedInWithPasswordOnly($operator)->post(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])->assertRedirect(route('home'));
    $this->get('/users')->assertOk();

    $this->signedInWithPasswordOnly($operator)->post(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
    $this->get('/users')->assertRedirect(route('mfa.challenge'));
    expect(AuditEntry::query()->where('action', AuditAction::RecoveryCodeUsed->value)->where('subject_id', $operator->id)->count())->toBe(1);
});

it('proves the factor of a session with a passkey of the own account only', function () {
    $operator = User::factory()->operator()->create();
    $authenticator = registerPasskeyFor($operator);
    $other = User::factory()->operator()->create();
    $stranger = registerPasskeyFor($other);
    $this->flushSession();

    // A passkey of another account is refused (VerifyPasskey with the account).
    $options = $this->signedInWithPasswordOnly($operator)->getJson(route('mfa.challenge.passkey-options'))->assertOk()->json('options');
    $this->postJson(route('mfa.challenge.passkey'), ['credential' => $stranger->assert($options)])->assertStatus(422);
    $this->get('/users')->assertRedirect(route('mfa.challenge'));

    $options = $this->getJson(route('mfa.challenge.passkey-options'))->json('options');
    $this->postJson(route('mfa.challenge.passkey'), ['credential' => $authenticator->assert($options)])->assertOk()->assertJsonStructure(['redirect']);
    $this->get('/users')->assertOk();
});

it('counts a passkey sign-in as a second factor', function () {
    $operator = User::factory()->operator()->create();
    $authenticator = registerPasskeyFor($operator);
    auth()->forgetGuards();
    $this->flushSession();

    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)])->assertSuccessful();

    $this->get('/users')->assertOk();
    expect(SessionAuthContext::of(session()->driver(), $operator)?->passkeyUserVerified)->toBeTrue();
});

it('satisfies mfa with the totp challenge of the password sign-in, by code or by recovery code', function () {
    $operator = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    $secret = withConfirmedTotp($operator);
    $codes = app(RecoveryCodes::class)->regenerate($operator, 'totp', 'totp');

    $this->post(route('login.store'), ['login' => $operator->username, 'password' => 'correct-horse-battery'])->assertRedirect(route('two-factor.login'));
    $this->get(route('two-factor.login'))->assertInertia(fn (Assert $page) => $page->component('auth/MfaChallenge')->where('mode', 'sign_in'));
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'aaaaa-aaaaa'])->assertSessionHasErrors('recovery_code');
    $this->post(route('two-factor.login.store'), ['recovery_code' => strtoupper($codes[1])])->assertRedirect();
    $this->get('/users')->assertOk();
    expect(app(RecoveryCodes::class)->remaining($operator))->toBe(9);

    $this->post(route('logout'));
    $this->post(route('login.store'), ['login' => $operator->username, 'password' => 'correct-horse-battery'])->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['code' => totpCode($secret)])->assertRedirect();
    $this->get('/users')->assertOk();
});

it('does not satisfy mfa with a password sign-in of an account whose only factor is a passkey', function () {
    $operator = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    registerPasskeyFor($operator);
    auth()->forgetGuards();
    $this->flushSession();

    $this->post(route('login.store'), ['login' => $operator->username, 'password' => 'correct-horse-battery'])->assertRedirect();
    $this->get('/users')->assertRedirect(route('mfa.challenge'));
});

it('no longer serves recovery codes after they were shown', function () {
    $user = User::factory()->operator()->create();
    withConfirmedTotp($user);

    // Fortify's routes, which read the codes again at any time, are gone.
    $this->actingAs($user)->get('/user/two-factor-recovery-codes')->assertNotFound();
    $this->withSession(confirmedFor($user, SecurityAction::RegenerateRecoveryCodes))->post('/user/two-factor-recovery-codes')->assertNotFound();

    $this->withSession(confirmedFor($user, SecurityAction::RegenerateRecoveryCodes))
        ->post(route('account.recovery-codes.regenerate'))->assertRedirect(route('account.recovery-codes'));
    // The page says that codes wait, never the codes (browser history, review round 1, I2).
    $this->get(route('account.recovery-codes'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('account/RecoveryCodes')->where('waiting', true)->missing('codes')->where('remaining', 10));
    $this->getJson(route('account.recovery-codes.fresh'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(10, 'codes');

    $this->getJson(route('account.recovery-codes.fresh'))->assertOk()->assertJsonPath('codes', null);
    $this->get(route('account.recovery-codes'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('waiting', false)->where('remaining', 10));
});

it('makes new recovery codes only with a fresh second factor', function () {
    $user = User::factory()->operator()->create();
    withConfirmedTotp($user);

    $this->actingAs($user)->post(route('account.recovery-codes.regenerate'))->assertSessionHasErrors('confirmation');
    expect(app(RecoveryCodes::class)->exists($user))->toBeFalse();
});

it('refuses new recovery codes for an account without a second factor', function () {
    $user = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RegenerateRecoveryCodes))
        ->post(route('account.recovery-codes.regenerate'))->assertSessionHasErrors('recovery_codes');
    expect(app(RecoveryCodes::class)->exists($user))->toBeFalse();
});

it('gives the first factor a set of recovery codes, shown once, and proves it in the session', function () {
    $operator = User::factory()->operator()->create();

    registerPasskeyFor($operator);

    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonCount(10, 'codes');
    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonPath('codes', null);
    // A second passkey makes no new set.
    registerPasskeyFor($operator);
    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonPath('codes', null);
    expect(app(RecoveryCodes::class)->remaining($operator))->toBe(10);
});

it('enrols the authenticator app of an account held at the door and lets it through', function () {
    $operator = User::factory()->operator()->create(['password' => 'correct-horse-battery']);

    $this->signedInWithPasswordOnly($operator)->get('/users')->assertRedirect(route('mfa.enroll'));
    $this->postJson('/confirmation/setup_totp/password', ['password' => 'correct-horse-battery'])->assertOk();
    $this->postJson(route('two-factor.enable'))->assertOk();
    $secret = decrypt((string) $operator->refresh()->two_factor_secret);
    $this->postJson(route('two-factor.confirm'), ['code' => totpCode($secret)])->assertOk();

    $this->get('/users')->assertOk();
    $this->getJson(route('account.recovery-codes.fresh'))->assertJsonCount(10, 'codes');
    expect($operator->refresh()->two_factor_recovery_codes)->toBeNull();
});

it('keeps the old app until the new one is confirmed', function () {
    $user = User::factory()->withRole(Roles::USER)->create();
    $old = withConfirmedTotp($user);

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::SetupTotp))->postJson(route('two-factor.enable'), ['force' => true])->assertOk();
    $user->refresh();
    $new = decrypt((string) $user->two_factor_pending_secret);
    expect(decrypt((string) $user->two_factor_secret))->toBe($old)
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        // The set-up shows the new secret, never the confirmed one.
        ->and($this->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secretKey'))->toBe($new);

    // A code of the old app does not confirm the new one; the old one still counts.
    $this->postJson(route('two-factor.confirm'), ['code' => totpCode($old)])->assertUnprocessable();
    expect(decrypt((string) $user->refresh()->two_factor_secret))->toBe($old);

    $this->postJson(route('two-factor.confirm'), ['code' => totpCode($new)])->assertOk();
    $user->refresh();
    expect(decrypt((string) $user->two_factor_secret))->toBe($new)
        ->and($user->two_factor_pending_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->not->toBeNull();
});

// Review round 1, I1: an abandoned "Neu einrichten" of the only app used to drop the
// confirmation, so the password alone could set up a new app (MFA downgrade).
it('does not open the password bootstrap when setting the only app up anew is abandoned', function () {
    $operator = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    $secret = withConfirmedTotp($operator);
    $codes = app(RecoveryCodes::class)->regenerate($operator, 'totp', 'totp');
    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::SetupTotp))->postJson(route('two-factor.enable'), ['force' => true])->assertOk();
    auth()->forgetGuards();
    $this->flushSession();

    // Somebody with the password only: held at the challenge, not sent to set up an app.
    $this->signedInWithPasswordOnly($operator->refresh())->get('/users')->assertRedirect(route('mfa.challenge'));
    $this->getJson('/confirmation/setup_totp')->assertForbidden()->assertJsonPath('next', 'challenge');
    $this->postJson('/confirmation/setup_totp/password', ['password' => 'correct-horse-battery'])->assertForbidden();
    expect(app(ConfirmationProofs::class)->kindsFor($operator, SecurityAction::SetupTotp))->toBe([ProofKind::Totp]);
    // The owner's recovery code still gets through the door.
    $this->post(route('mfa.challenge.recovery'), ['recovery_code' => $codes[0]])->assertRedirect('/users');
    $this->get('/users')->assertOk();
    // And the old app still signs in.
    expect(decrypt((string) $operator->refresh()->two_factor_secret))->toBe($secret);
});

it('shows no secret of a confirmed app when no set-up is open', function () {
    $user = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($user);

    $this->actingAs($user)->getJson(route('two-factor.secret-key'))->assertForbidden();
    $this->withSession(['confirmation.flows' => ['setup_totp' => confirmedFor($user, SecurityAction::SetupTotp)['confirmation.proofs']['setup_totp']]])
        ->getJson(route('two-factor.secret-key'))->assertNotFound();
});

it('refuses to remove the last second factor of an account that needs one', function () {
    $operator = User::factory()->operator()->create();
    withConfirmedTotp($operator);

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::RemoveTotp))
        ->deleteJson(route('two-factor.disable'))->assertStatus(422)->assertJsonPath('error', 'last_second_factor');
    expect($operator->refresh()->two_factor_confirmed_at)->not->toBeNull();

    // With a passkey beside it, the app may go; the codes stay with the passkey.
    registerPasskeyFor($operator);
    $this->withSession(confirmedFor($operator, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk();
    expect($operator->refresh()->two_factor_secret)->toBeNull()
        ->and(app(RecoveryCodes::class)->exists($operator))->toBeTrue();
});

it('deletes the recovery codes with the last second factor of an account that may go without', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($friend);
    app(RecoveryCodes::class)->regenerate($friend, 'totp', 'totp');

    $this->actingAs($friend)->withSession(confirmedFor($friend, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk();
    expect(app(RecoveryCodes::class)->exists($friend))->toBeFalse();
});

it('logs every change of the own second factors', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['password' => 'correct-horse-battery']);
    registerPasskeyFor($user);
    $passkey = (int) $user->passkeys()->value('id');
    $this->withSession(confirmedFor($user, SecurityAction::RenamePasskey))->patch(route('passkey.rename', $passkey), ['name' => 'Phone']);
    $this->withSession(confirmedFor($user, SecurityAction::SetupTotp))->postJson(route('two-factor.enable'))->assertOk();
    $this->postJson(route('two-factor.confirm'), ['code' => totpCode(decrypt((string) $user->refresh()->two_factor_secret))])->assertOk();
    $this->withSession(confirmedFor($user, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk();
    $this->withSession(confirmedFor($user, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', $passkey))->assertSuccessful();

    $actions = AuditEntry::query()->where('subject_id', $user->id)->orderBy('id')->pluck('action')->all();
    expect($actions)->toContain('user.passkey_add', 'user.recovery_codes', 'user.passkey_rename', 'user.totp_setup', 'user.totp_enable', 'user.totp_remove', 'user.passkey_remove')
        ->and(app(RecoveryCodes::class)->exists($user))->toBeFalse();
});

it('logs every recovery and every factor removal by an operator', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($sam);
    $codes = app(RecoveryCodes::class)->regenerate($sam, 'totp', 'totp');

    // A recovery code used in place of the factor.
    $this->signedInWithPasswordOnly($sam)->post(route('mfa.challenge.recovery'), ['recovery_code' => $codes[2]]);
    // The operator's last resort: the factor goes, a recovery invitation comes.
    auth()->forgetGuards();
    $this->flushSession();
    $answer = $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ResetFactors))->withHeader('X-Requested-With', 'tesserarr')
        ->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'totp'])->assertCreated();

    $invitation = Invitation::query()->where('for_user_id', $sam->id)->sole();
    expect($invitation->kind)->toBe(InvitationKind::Recovery)
        ->and($answer->json('url'))->toBeString()
        ->and(AuditEntry::query()->where('action', AuditAction::RecoveryCodeUsed->value)->where('subject_id', $sam->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', AuditAction::FactorReset->value)->where('subject_id', $sam->id)->where('actor_id', $operator->id)->sole()->context)
        ->toBe(['factor' => 'totp', 'invitation' => (int) $invitation->id])
        ->and(AuditEntry::query()->where('action', AuditAction::InvitationIssued->value)->where('subject_id', $sam->id)->exists())->toBeTrue()
        ->and($sam->refresh()->two_factor_secret)->toBeNull()
        ->and(app(RecoveryCodes::class)->exists($sam))->toBeFalse();
});

it('lets an operator remove the last factor of another account only together with a recovery invitation', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->withRole(Roles::USER)->create();
    registerPasskeyFor($sam);
    $passkey = (int) $sam->passkeys()->value('id');
    auth()->forgetGuards();
    $this->flushSession();

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ResetFactors))->withHeader('X-Requested-With', 'tesserarr')
        ->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'passkey', 'passkey' => $passkey])->assertCreated();

    expect($sam->passkeys()->count())->toBe(0)
        ->and(Invitation::query()->where('for_user_id', $sam->id)->where('kind', InvitationKind::Recovery->value)->count())->toBe(1);
});

it('removes no factor when the recovery invitation is refused', function () {
    // An account with users.manage but without invitations.create.
    $manager = accountWithCustomRole(Permission::UsersView, Permission::UsersManage);
    $sam = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($sam);

    $this->actingAs($manager)->withSession(confirmedFor($manager, SecurityAction::ResetFactors))->withHeader('X-Requested-With', 'tesserarr')
        ->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'totp'])->assertForbidden();

    expect($sam->refresh()->two_factor_secret)->not->toBeNull()
        ->and(Invitation::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::FactorReset->value)->sole()->outcome)->toBe(AuditOutcome::Denied);
});

it('issues no invitation when the factor is not there, and never for the own account', function () {
    $operator = User::factory()->operator()->create();
    withConfirmedTotp($operator);
    $sam = User::factory()->withRole(Roles::USER)->create();
    $app = fn () => $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ResetFactors))->withHeader('X-Requested-With', 'tesserarr');

    $app()->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'totp'])->assertNotFound()->assertJsonPath('message', 'not_there');
    $app()->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'passkey', 'passkey' => 999999])->assertNotFound();
    $app()->postJson("/api/v1/app/users/{$operator->id}/factors/reset", ['factor' => 'totp'])->assertStatus(422)->assertJsonPath('message', 'own_account');
    $app()->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'sms'])->assertStatus(422);

    expect(Invitation::query()->count())->toBe(0)
        ->and($operator->refresh()->two_factor_secret)->not->toBeNull()
        // Each refusal is in the log, with its reason (review round 1, M7).
        ->and(AuditEntry::query()->where('action', AuditAction::FactorReset->value)->where('outcome', AuditOutcome::Denied)->orderBy('id')->pluck('context')->map(fn ($c) => $c['reason'] ?? null)->all())
        ->toBe(['not_there', 'not_there', 'own_account']);
    // An unknown factor never passes the form; refused by the service it is logged too.
    expect(fn () => app(FactorReset::class)->reset($operator, $sam, 'sms'))->toThrow(FactorResetRefused::class);
    expect(AuditEntry::query()->where('action', AuditAction::FactorReset->value)->latest('id')->first()?->context)->toBe(['factor' => 'sms', 'reason' => 'unknown_factor']);
});

it('signs the account out everywhere when an operator resets a factor, whatever the session driver', function (string $driver) {
    config(['session.driver' => $driver]);
    app('session')->forgetDrivers();
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->withRole(Roles::USER)->create(['remember_token' => 'remembered']);
    withConfirmedTotp($sam);

    $this->actingAs($sam)->get('/account')->assertOk();
    $epoch = $sam->refresh()->sign_in_epoch;
    app(FactorReset::class)->reset($operator, $sam, 'all');

    // Sam's open session is gone on its next request, and "remember me" with it.
    $this->get('/account')->assertRedirect(route('login'));
    $this->assertGuest('web');
    expect($sam->refresh()->remember_token)->toBeNull()
        ->and($sam->sign_in_epoch)->toBe($epoch + 1);

    // A new sign-in belongs to the new epoch and stays.
    auth()->forgetGuards();
    $this->flushSession();
    $sam->forceFill(['password' => 'correct-horse-battery'])->save();
    $this->post(route('login.store'), ['login' => $sam->username, 'password' => 'correct-horse-battery'])->assertRedirect();
    $this->get('/account')->assertOk();
})->with(['array', 'database']);

// Security review (MEDIUM): a secret of an abandoned set-up must not outlive the reset.
it('drops a pending secret on every revocation of the app, so it cannot be confirmed afterwards', function (Closure $revoke) {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($sam);
    registerPasskeyFor($sam);
    $this->withSession(confirmedFor($sam, SecurityAction::SetupTotp))->postJson(route('two-factor.enable'), ['force' => true])->assertOk();
    $pending = decrypt((string) $sam->refresh()->two_factor_pending_secret);

    $revoke($operator, $sam);

    expect($sam->refresh()->two_factor_pending_secret)->toBeNull()
        ->and(app(MfaPolicy::class)->hasSecondFactor($sam->refresh()) || $sam->two_factor_secret === null)->toBeTrue();
    auth()->forgetGuards();
    $this->flushSession();
    // A fresh session of the current epoch (the reset ended the older ones), with the set-up flow open.
    $this->actingAs($sam)->withSession([
        SignInEpoch::SESSION_KEY => $sam->sign_in_epoch,
        'confirmation.flows' => ['setup_totp' => confirmedFor($sam, SecurityAction::SetupTotp)['confirmation.proofs']['setup_totp']],
    ])
        ->postJson(route('two-factor.confirm'), ['code' => totpCode($pending)])->assertUnprocessable();
    expect($sam->refresh()->two_factor_confirmed_at === null || decrypt((string) $sam->two_factor_secret) !== $pending)->toBeTrue();
})->with([
    'operator resets the app' => [fn (User $operator, User $sam) => app(FactorReset::class)->reset($operator, $sam, 'totp')],
    'operator resets a passkey' => [fn (User $operator, User $sam) => app(FactorReset::class)->reset($operator, $sam, 'passkey', (int) $sam->passkeys()->value('id'))],
    'operator resets everything' => [fn (User $operator, User $sam) => app(FactorReset::class)->reset($operator, $sam, 'all')],
    'the owner removes the app' => [fn (User $operator, User $sam) => test()->actingAs($sam)->withSession(confirmedFor($sam, SecurityAction::RemoveTotp))->deleteJson(route('two-factor.disable'))->assertOk()],
]);

it('counts a pending secret as no second factor', function () {
    $user = User::factory()->create(['two_factor_pending_secret' => encrypt('PENDINGSECRET')]);

    expect(app(MfaPolicy::class)->hasSecondFactor($user))->toBeFalse();
});

it('shows the second factors of an account to the operator, never a secret or a code', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->withRole(Roles::USER)->create();
    withConfirmedTotp($sam);
    app(RecoveryCodes::class)->regenerate($sam, 'totp', 'totp');

    $page = $this->actingAs($operator)->get("/users/{$sam->id}")->assertOk();
    $page->assertInertia(fn (Assert $p) => $p->where('mfa.required', false)->where('mfa.recovery.remaining', 10)->has('mfa.totp_at')->where('mfa.passkeys', []));
    expect($page->getContent())->not->toContain((string) $sam->two_factor_secret);

    // The list does not carry the second factors: they are on the page of the account (issue #282).
    $rows = collect($this->get('/users')->viewData('page')['props']['users'])->keyBy('id');
    expect($rows[$sam->id])->not->toHaveKey('mfa');
});

it('switches the second factor for everybody on the sign-in settings, logged', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get(route('settings.sign-in.edit'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/settings/SignIn')->where('mfa.everybody', false));
    $this->put(route('settings.sign-in.update'), ['mfa_everybody' => true])->assertRedirect();

    expect(app(MfaPolicy::class)->requiredForEverybody())->toBeTrue()
        ->and(AuditEntry::query()->where('action', AuditAction::SettingChanged->value)->latest('id')->first()?->context)->toBe(['key' => MfaPolicy::SETTING, 'value' => true]);

    $friend = User::factory()->withRole(Roles::USER)->create();
    $this->actingAs($friend)->get(route('settings.sign-in.edit'))->assertForbidden();
});

// Operator ruling 02.12.2026: the upstream bootstrap is defined for task 13, never offered before it.
it('offers an account without a password and without a factor no way to confirm the set-up yet', function () {
    $user = User::factory()->operator()->create(['password' => null]);

    expect(app(ConfirmationProofs::class)->kindsFor($user, SecurityAction::SetupTotp))->toBe([])
        ->and(ProofKind::tryFrom('upstream_bootstrap'))->toBe(ProofKind::UpstreamBootstrap);
});
