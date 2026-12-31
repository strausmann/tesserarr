<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\SetupCode;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The first run with a one-time code (task 11, Spec 9.1 as amended 26.11.2026):
| while no active operator exists "/" shows the setup page; whoever enters the
| code and chooses a password or a passkey becomes the first operator. Then
| the page is gone for good.
*/

function setupCode(): string
{
    return (string) app(SetupCode::class)->issue(Actor::cli('test'));
}

/** Enters $code on the setup page and completes it with a password; the response of the last step. */
function completeSetup(string $code, string $username = 'alex'): TestResponse
{
    test()->post('/setup', ['code' => $code])->assertRedirect(route('setup.show'))->assertSessionHasNoErrors();
    $invitation = (int) Invitation::query()->where('token_hash', Invitation::hashOf($code))->value('id');

    return test()->post("/invite/{$invitation}/password", ['username' => $username, 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
}

it('shows the setup page only while no operator exists', function () {
    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('setup/Setup'));

    User::factory()->operator()->create();

    $this->get('/')->assertRedirect(route('login'));
    // Once an operator existed the first run stays closed, also when every
    // operator is locked later (re-review N1: an operator made before task 11
    // or by artisan is seen on the first look and recorded).
    DB::table('users')->update(['locked_at' => now()]);
    $this->get('/')->assertRedirect(route('login'));
    $this->get('/setup')->assertNotFound();
});

it('closes the first run for good when the first operator comes from the console', function () {
    // Re-review N1: tesserarr:role:assign makes the first operator; nothing
    // looks at the setup page in between, then every operator is locked by SQL.
    User::factory()->create(['username' => 'alex']);
    $this->artisan('tesserarr:role:assign', ['username' => 'alex', 'role' => 'operator'])->assertSuccessful();
    expect(app(Settings::class)->get(SetupCode::COMPLETED))->not->toBeNull();

    DB::table('users')->update(['locked_at' => now()]);

    $this->get('/setup')->assertNotFound();
    $this->get('/')->assertRedirect(route('login'));
    $this->artisan('tesserarr:setup-code')->assertFailed();
});

it('refuses setup without the one-time code', function (string $code) {
    setupCode();

    $this->from('/')->post('/setup', ['code' => $code])->assertSessionHasErrors('code');

    expect(User::query()->count())->toBe(0);
})->with([
    'made up' => [str_repeat('A', 43)],
    'empty' => [''],
    'an access invitation' => [fn () => app(InvitationService::class)->issue(Actor::cli('test'))->plainToken],
]);

it('makes the redeemer of the setup code an operator', function () {
    completeSetup(setupCode())->assertRedirect(route('dashboard'));

    $user = User::query()->where('username', 'alex')->sole();
    expect($user->hasRole('operator'))->toBeTrue();
    $this->assertAuthenticatedAs($user);
    expect(AuditEntry::query()->where('action', 'invitation.redeem')->where('actor_type', 'setup')->where('actor_id', $user->id)->exists())->toBeTrue();
});

it('closes setup for good once an operator exists', function () {
    $code = setupCode();
    $other = setupCode(); // replaces the first

    expect(Invitation::query()->where('token_hash', Invitation::hashOf($code))->value('revoked_at'))->not->toBeNull();

    completeSetup($other)->assertRedirect(route('dashboard'));
    auth()->logout();
    $this->flushSession();

    $this->get('/setup')->assertNotFound();
    $this->post('/setup', ['code' => $other])->assertNotFound();
    expect(app(SetupCode::class)->issue(Actor::cli('test')))->toBeNull()
        ->and(Invitation::query()->where('kind', InvitationKind::Setup->value)->whereNull('redeemed_at')->whereNull('revoked_at')->count())->toBe(0);
    $this->artisan('tesserarr:setup-code')->assertFailed();
});

it('expires the setup code after 24 hours', function () {
    $code = setupCode();
    DB::table('invitations')->where('token_hash', Invitation::hashOf($code))->update(['expires_at' => DB::raw("now() - interval '1 second'")]);

    $this->from('/')->post('/setup', ['code' => $code])->assertSessionHasErrors('code');
    expect(User::query()->count())->toBe(0);

    // A new code is valid for exactly 24 hours.
    $fresh = Invitation::query()->where('token_hash', Invitation::hashOf(setupCode()))->sole();
    expect((int) round($fresh->created_at->diffInMinutes($fresh->expires_at)))->toBe(SetupCode::VALID_HOURS * 60);
});

it('writes the setup code to the log only while no operator exists', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged) {
        $logged[] = $entry->message;
    });

    $this->artisan('tesserarr:start')->assertSuccessful();
    $codes = array_values(array_filter($logged, fn (string $m) => preg_match('/Setup code .*: [A-Za-z0-9_-]{43}$/', $m) === 1));
    expect($codes)->toHaveCount(1);

    User::factory()->operator()->create();
    $logged = [];
    $this->artisan('tesserarr:start')->assertSuccessful()->doesntExpectOutputToContain('Setup code');
    expect(array_filter($logged, fn (string $m) => str_contains($m, 'Setup code')))->toBe([]);
    expect(Invitation::query()->where('kind', 'setup')->whereNull('revoked_at')->count())->toBe(0);
});

it('throttles setup attempts per address and, over all addresses, refused codes', function () {
    setupCode();
    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])->post('/setup', ['code' => str_repeat('B', 43)])->assertStatus(302);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])->post('/setup', ['code' => str_repeat('B', 43)])->assertTooManyRequests();

    foreach (range(1, 295) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:{$i}::1"])->post('/setup', ['code' => str_repeat('B', 43)])->assertStatus(302);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->post('/setup', ['code' => str_repeat('B', 43)])->assertTooManyRequests();
});

it('prints a new code with tesserarr:setup-code and revokes the older one', function () {
    $old = setupCode();

    $this->artisan('tesserarr:setup-code')->assertSuccessful()->expectsOutputToContain('Setup code');

    expect(Invitation::query()->where('token_hash', Invitation::hashOf($old))->value('revoked_at'))->not->toBeNull()
        ->and(Invitation::query()->where('kind', 'setup')->whereNull('revoked_at')->count())->toBe(1);
});

it('keeps the first-factor step of the setup after a refused password and a reload', function () {
    $code = setupCode();
    $this->post('/setup', ['code' => $code])->assertRedirect(route('setup.show'));
    $invitation = (int) Invitation::query()->where('token_hash', Invitation::hashOf($code))->value('id');

    $this->get('/setup')->assertOk()->assertInertia(fn (Assert $page) => $page->where('reservation.invitation', $invitation));
    $this->from('/setup')->post("/invite/{$invitation}/password", ['username' => 'alex', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertRedirect('/setup')->assertSessionHasErrors('password');
    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('setup/Setup')->where('reservation.invitation', $invitation));

    // Another session holds nothing and sees the code form.
    $this->flushSession();
    $this->get('/setup')->assertOk()->assertInertia(fn (Assert $page) => $page->where('reservation', null));
    expect(User::query()->count())->toBe(0);
});

it('stays closed for good after the setup made the first operator, also when no operator is left', function () {
    // Task review M2: closed is a stored fact, not a count of operators.
    completeSetup(setupCode())->assertRedirect();
    auth()->logout();
    $this->flushSession();
    expect(app(Settings::class)->get(SetupCode::COMPLETED))->not->toBeNull();

    DB::table('users')->update(['locked_at' => now()]);

    $this->get('/setup')->assertNotFound();
    $this->get('/')->assertRedirect(route('login'));
    $this->artisan('tesserarr:setup-code')->assertFailed();
    expect(app(SetupCode::class)->issue(Actor::cli('test')))->toBeNull();
});

it('keeps a valid setup code on a restart and writes a new one only when none is valid', function () {
    // Task review M3: a restart or a second web instance must not revoke the code someone is redeeming.
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged) {
        $logged[] = $entry->message;
    });

    $this->artisan('tesserarr:start')->assertSuccessful();
    $this->artisan('tesserarr:start')->assertSuccessful()->expectsOutputToContain('A setup code is valid until');
    expect(Invitation::query()->where('kind', 'setup')->count())->toBe(1)
        ->and(Invitation::query()->where('kind', 'setup')->whereNull('revoked_at')->count())->toBe(1)
        ->and(array_filter($logged, fn (string $m) => preg_match('/Setup code .*: [A-Za-z0-9_-]{43}$/', $m) === 1))->toHaveCount(1);

    // Expired: the next start writes a new one.
    DB::table('invitations')->where('kind', 'setup')->update(['expires_at' => DB::raw("now() - interval '1 minute'")]);
    $this->artisan('tesserarr:start')->assertSuccessful();
    expect(Invitation::query()->where('kind', 'setup')->count())->toBe(2);
});
