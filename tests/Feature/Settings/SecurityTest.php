<?php

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

uses(RefreshDatabase::class);

test('security page is displayed', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Security')
            ->where('canManagePasskeys', true)
            ->where('passkeys', [])
            // The authenticator app moved to "My account" (task 12).
            ->missing('canManageTwoFactor')
            ->missing('twoFactorEnabled'),
        );
});

test('security page opens without the session-wide password confirmation', function () {
    // Task 11: every change on the page needs a fresh second factor for
    // itself (ConfirmationProof); the page shows no secret.
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('security.edit'))->assertOk();
});

test('security page renders without two factor when feature is disabled', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Security')
            ->where('canManagePasskeys', false)
            ->where('passkeys', [])
            ->missing('twoFactorEnabled')
            ->missing('requiresConfirmation'),
        );
});

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->withSession(confirmedFor($user, SecurityAction::ChangePassword))
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->withSession(confirmedFor($user, SecurityAction::ChangePassword))
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});

test('the password is changed only with a fresh second factor for that change', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasErrors('confirmation');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});

it('lets an account without a password set its first one after a fresh passkey confirmation', function () {
    // Task review M4: a passkey-only account sets a password with the proof
    // of change_password, without a current password; and not without the proof.
    $user = User::factory()->create(['password' => null]);
    $body = ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];

    $this->actingAs($user)->get(route('security.edit'))->assertInertia(fn ($page) => $page->where('hasPassword', false));
    $this->from(route('security.edit'))->put(route('user-password.update'), $body)->assertSessionHasErrors('confirmation');
    expect($user->refresh()->password)->toBeNull();

    $this->withSession(confirmedFor($user, SecurityAction::ChangePassword))->from(route('security.edit'))
        ->put(route('user-password.update'), $body)->assertSessionHasNoErrors();
    expect(Hash::check('a-long-password-1', $user->refresh()->password))->toBeTrue();
});

it('keeps the confirmation when the form is refused and uses it up once the change is made', function () {
    // Task review M5: a typo in the form does not cost the confirmation.
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::ChangePassword));
    $body = ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];

    $this->from(route('security.edit'))->put(route('user-password.update'), [...$body, 'current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password');
    $this->from(route('security.edit'))->put(route('user-password.update'), [...$body, 'current_password' => 'password'])
        ->assertSessionHasNoErrors();
    expect(Hash::check('a-long-password-1', $user->refresh()->password))->toBeTrue();

    // Used up now: the next change needs a new confirmation.
    $this->from(route('security.edit'))->put(route('user-password.update'), ['password' => 'another-long-password-2', 'password_confirmation' => 'another-long-password-2', 'current_password' => 'a-long-password-1'])
        ->assertSessionHasErrors('confirmation');
});

it('holds wrong current passwords under a kept proof to the hourly budget of the account', function () {
    // Re-review N3: the proof survives a refused form (M5), so the current
    // password must not be checkable without limit: the form shares the
    // budget of guesses at a factor (20 an hour per account).
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::ChangePassword));
    $body = ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];

    foreach (range(1, 20) as $i) {
        $this->from(route('security.edit'))->put(route('user-password.update'), [...$body, 'current_password' => "wrong-{$i}"])
            ->assertSessionHasErrors('current_password');
        if ($i % 5 === 0) {
            $this->travel(61)->seconds();
            $this->withSession(confirmedFor($user, SecurityAction::ChangePassword));
        }
    }
    $this->from(route('security.edit'))->put(route('user-password.update'), [...$body, 'current_password' => 'password'])
        ->assertSessionHasErrors('current_password');
    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});
