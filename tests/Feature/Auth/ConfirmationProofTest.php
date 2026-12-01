<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Mfa\ConfirmationProof;
use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| ConfirmationProof (task 11; Spec, "Bestätigung von Sicherheitsänderungen"):
| a fresh second factor for exactly one security change, at most five minutes,
| bound to the account and the action. The password counts only for an account
| without a second factor, and only to set up the first one.
*/

/** An account with a passkey, registered through the routes with a proof issued directly. */
function accountWithPasskey(): array
{
    $user = User::factory()->create();
    $authenticator = new VirtualAuthenticator;
    test()->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AddPasskey));
    $options = test()->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    test()->postJson(route('passkey.store'), ['name' => 'Laptop', 'credential' => $authenticator->register($options)])->assertSuccessful();

    return [$user, $authenticator];
}

/** An account with a confirmed authenticator app; returns the account and its TOTP secret. */
function accountWithTotp(): array
{
    $secret = app(Google2FA::class)->generateSecretKey();
    $user = User::factory()->create();
    $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();

    return [$user, $secret];
}

/** Confirms $action with the passkey of $authenticator through the dialog's routes. */
function confirmWithPasskey(User $user, VirtualAuthenticator $authenticator, string $action): TestResponse
{
    $options = test()->actingAs($user)->getJson("/confirmation/{$action}/passkey/options")->assertOk()->json('options');

    return test()->postJson("/confirmation/{$action}/passkey", ['credential' => $authenticator->assert($options)]);
}

/** Registers a second passkey; the proof must already be in the session. */
function registerAnotherPasskey(User $user): TestResponse
{
    $options = test()->actingAs($user)->getJson(route('passkey.registration-options'));
    if ($options->status() !== 200) {
        return $options;
    }

    return test()->postJson(route('passkey.store'), ['name' => 'Phone', 'credential' => (new VirtualAuthenticator)->register($options->json('options'))]);
}

it('refuses to add a passkey with only a password when a second factor exists', function () {
    [$user] = accountWithPasskey();

    $this->actingAs($user)->postJson('/confirmation/add_passkey/password', ['password' => 'password'])->assertForbidden();
    registerAnotherPasskey($user)->assertForbidden()->assertJson(['error' => 'confirmation_required']);

    expect($user->passkeys()->count())->toBe(1);
});

it('adds a passkey after a fresh passkey assertion', function () {
    [$user, $authenticator] = accountWithPasskey();

    confirmWithPasskey($user, $authenticator, 'add_passkey')->assertOk()->assertJson(['confirmed' => true, 'kind' => 'passkey']);
    registerAnotherPasskey($user)->assertSuccessful();

    expect($user->passkeys()->count())->toBe(2);
});

it('adds a passkey after a valid totp code', function () {
    [$user, $secret] = accountWithTotp();

    $this->actingAs($user)->postJson('/confirmation/add_passkey/totp', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertOk()->assertJson(['kind' => 'totp']);
    registerAnotherPasskey($user)->assertSuccessful();

    expect($user->passkeys()->count())->toBe(1);
});

it('rejects a reused totp code within the same window', function () {
    [$user, $secret] = accountWithTotp();
    $code = app(Google2FA::class)->getCurrentOtp($secret);

    $this->actingAs($user)->postJson('/confirmation/add_passkey/totp', ['code' => $code])->assertOk();
    $this->postJson('/confirmation/issue_token/totp', ['code' => $code])->assertUnprocessable()->assertJsonValidationErrors('code');

    expect(app(ConfirmationProofs::class)->has(session()->driver(), $user, SecurityAction::IssueToken))->toBeFalse();
});

it('consumes the proof after one action', function () {
    [$user, $authenticator] = accountWithPasskey();

    confirmWithPasskey($user, $authenticator, 'pgp_key')->assertOk();
    $this->delete('/account/pgp-key')->assertSessionHasNoErrors();
    $this->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');

    expect(AuditEntry::query()->where('action', 'user.pgp_key_remove')->count())->toBe(1);
});

it('expires the proof after five minutes', function () {
    [$user, $authenticator] = accountWithPasskey();

    confirmWithPasskey($user, $authenticator, 'pgp_key')->assertOk();
    $this->travel(ConfirmationProof::TTL_SECONDS + 1)->seconds();

    $this->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
});

it('binds the proof to the action it was issued for', function () {
    [$user, $authenticator] = accountWithPasskey();

    confirmWithPasskey($user, $authenticator, 'issue_token')->assertOk();

    $this->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
    // Still there for its own action.
    expect(app(ConfirmationProofs::class)->has(session()->driver(), $user, SecurityAction::IssueToken))->toBeTrue();

    // A valid proof of another action in the slot of this one does not count either.
    $tokenProof = (new ConfirmationProof(ProofKind::Passkey, $user->id, SecurityAction::IssueToken, CarbonImmutable::now()))->toSession((string) config('app.key'));
    $this->withSession(['confirmation.proofs' => ['pgp_key' => $tokenProof]])->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
});

it('binds the proof to the account it was issued for', function () {
    [$user] = accountWithPasskey();
    $other = User::factory()->create();
    app(ConfirmationProofs::class)->issue(session()->driver(), $user, SecurityAction::PgpKey, ProofKind::Passkey);

    $this->actingAs($other)->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
});

it('accepts the password only to set up the first second factor', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('/confirmation/add_passkey')->assertOk()->assertJson(['kinds' => ['password_bootstrap']]);
    $this->getJson('/confirmation/issue_token')->assertOk()->assertJson(['kinds' => []]);
    $this->postJson('/confirmation/issue_token/password', ['password' => 'password'])->assertForbidden();
    $this->postJson('/confirmation/add_passkey/password', ['password' => 'wrong'])->assertUnprocessable();

    $this->postJson('/confirmation/add_passkey/password', ['password' => 'password'])->assertOk()->assertJson(['kind' => 'password_bootstrap']);
    registerAnotherPasskey($user)->assertSuccessful();
    expect($user->passkeys()->count())->toBe(1);
});

it('refuses a passkey assertion of another user', function () {
    [$alice] = accountWithPasskey();
    auth()->logout();
    $this->flushSession();
    [, $bobsAuthenticator] = accountWithPasskey();

    confirmWithPasskey($alice, $bobsAuthenticator, 'pgp_key')->assertUnprocessable()->assertJsonValidationErrors('credential');
    expect(app(ConfirmationProofs::class)->has(session()->driver(), $alice, SecurityAction::PgpKey))->toBeFalse();
});

it('rejects a proof whose stored fields were changed', function () {
    [$user] = accountWithPasskey();
    $entry = (new ConfirmationProof(ProofKind::Passkey, $user->id, SecurityAction::IssueToken, CarbonImmutable::now()))->toSession((string) config('app.key'));
    $entry['action'] = 'pgp_key';

    $this->actingAs($user)->withSession(['confirmation.proofs' => ['pgp_key' => $entry]])->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
});

it('tells the dialog whether a fresh proof is there already', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('/confirmation/issue_token')->assertOk()->assertJson(['confirmed' => false]);
    $this->withSession(confirmedFor($user, SecurityAction::IssueToken))->getJson('/confirmation/issue_token')->assertJson(['confirmed' => true]);
    $this->getJson('/confirmation/not_an_action')->assertNotFound();
});

it('lets only one of two requests that loaded the same proof through', function () {
    // Two parallel requests of one session both read the session before either
    // saves it; here: the same session values sent twice.
    $user = User::factory()->operator()->create();
    $session = confirmedFor($user, SecurityAction::IssueToken);
    $body = ['name' => 'Twice', 'permissions' => ['catalog.browse'], 'expires' => '90'];

    $this->actingAs($user, 'web')->withSession($session)->postJson('/api/v1/app/tokens', $body, ['X-Requested-With' => 'tesserarr'])->assertSuccessful();
    $this->withSession($session)->postJson('/api/v1/app/tokens', $body, ['X-Requested-With' => 'tesserarr'])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required']);

    expect(DB::table('personal_access_tokens')->where('name', 'Twice')->count())->toBe(1);
});

it('lets only one of two parallel last steps of a passkey registration through', function () {
    // Task review M1 (G2): both requests carry the same open flow in their copy of the session.
    $user = User::factory()->create();
    $authenticator = new VirtualAuthenticator;
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AddPasskey));
    $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $flows = ['confirmation.flows' => session('confirmation.flows'), 'passkey.registration_options' => session('passkey.registration_options')];
    $credential = $authenticator->register($options);

    $this->withSession($flows)->postJson(route('passkey.store'), ['name' => 'One', 'credential' => $credential])->assertSuccessful();
    $this->withSession($flows)->postJson(route('passkey.store'), ['name' => 'Two', 'credential' => $credential])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required']);

    expect($user->passkeys()->count())->toBe(1);
});

it('closes the set-up of the authenticator app with its first code', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::SetupTotp));
    $this->postJson('/user/two-factor-authentication')->assertSuccessful();
    $this->getJson('/user/two-factor-secret-key')->assertOk();
    $secret = decrypt($user->refresh()->two_factor_secret);

    // A wrong first code keeps the set-up open for the next try (Codex review).
    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])->assertUnprocessable();
    $this->getJson('/user/two-factor-secret-key')->assertOk();

    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertSuccessful();

    // After the first code neither the secret nor the QR code are open any more.
    $this->getJson('/user/two-factor-secret-key')->assertForbidden();
    $this->getJson('/user/two-factor-qr-code')->assertForbidden();
});

it('shows new recovery codes once, right after making them', function () {
    [$user] = accountWithTotp();
    // Task 12: our own codes, made only with a fresh second factor.
    $this->actingAs($user)->post('/account/recovery-codes')->assertSessionHasErrors('confirmation');

    $this->withSession(confirmedFor($user, SecurityAction::RegenerateRecoveryCodes))->post('/account/recovery-codes')->assertRedirect('/account/recovery-codes');
    $codes = $this->get('/account/recovery-codes')->assertOk();
    $codes->assertInertia(fn (AssertableInertia $page) => $page->has('codes', 10));
    // Re-review N4: the plain codes are stored by no cache.
    expect($codes->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/account/recovery-codes')->assertInertia(fn (AssertableInertia $page) => $page->where('codes', null));
});

it('limits totp codes in the confirmation dialog per hour and logs reaching the limit once', function () {
    // Task review M6: 5 a minute and 20 an hour per account.
    [$user] = accountWithTotp();
    $this->actingAs($user);

    foreach (range(1, 20) as $i) {
        $this->postJson('/confirmation/pgp_key/totp', ['code' => '000000'])->assertUnprocessable();
        if ($i % 5 === 0) {
            $this->travel(61)->seconds();
        }
    }
    $this->postJson('/confirmation/pgp_key/totp', ['code' => '000000'])->assertTooManyRequests();
    $this->postJson('/confirmation/pgp_key/totp', ['code' => '000000'])->assertTooManyRequests();

    expect(AuditEntry::query()->where('action', 'user.confirmation_throttled')->count())->toBe(1);
});

it('does not give the proof back when a validation error follows a side effect', function () {
    // Security review of the M5 fix: a ValidationException can come after the
    // action had an effect (Fortify, laravel/passkeys, a late validate()).
    // The proof is used up before the request runs and never refunded; only
    // a FormRequest is validated first.
    Route::middleware(['web', 'auth', 'confirmed:pgp_key'])->post('/test-only/side-effect', function () {
        Cache::increment('test-only-side-effects');

        throw ValidationException::withMessages(['field' => 'late']);
    });
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::PgpKey));

    $this->from('/account')->post('/test-only/side-effect')->assertSessionHasErrors('field');
    $this->from('/account')->post('/test-only/side-effect')->assertSessionHasErrors('confirmation');

    expect(Cache::get('test-only-side-effects'))->toBe(1);
});

it('limits password guesses in the confirmation dialog per hour like totp codes', function () {
    // Re-review N2: an account without a second factor confirms with its
    // password; guessing it there is held to 20 an hour as well.
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach (range(1, 20) as $i) {
        $this->postJson('/confirmation/add_passkey/password', ['password' => 'wrong'])->assertUnprocessable();
        if ($i % 5 === 0) {
            $this->travel(61)->seconds();
        }
    }
    $this->postJson('/confirmation/add_passkey/password', ['password' => 'password'])->assertTooManyRequests();
    expect(AuditEntry::query()->where('action', 'user.confirmation_throttled')->count())->toBe(1);
});
