<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\FirstFactor;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Invitations\UsernameTaken;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| The username a person chooses while redeeming an invitation (#208): it is
| normalised (lower case, NFC) before it is checked, and a name that is taken
| between the check and the end of the redemption answers 422 on `username`,
| not 500, and leaves the invitation redeemable.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create(['username' => 'alex']);
});

/** Reserves a fresh access invitation over HTTP: the session now holds the reservation; returns its id. */
function reserveRedeemInvitation(): int
{
    $issued = app(InvitationService::class)->issue(Actor::user(test()->operator));
    test()->post('/invite/reserve', ['token' => $issued->plainToken])->assertRedirect();

    return (int) $issued->invitation->getKey();
}

/** @return array<string, string> */
function redemptionForm(string $username): array
{
    return ['username' => $username, 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];
}

/**
 * Takes the name away at the moment the account is made: after the check of the request, before the INSERT, on a
 * connection of its own and committed, as a second redemption or a rename would. (An insert on the connection of the
 * test would be undone with the savepoint of the failed attempt, and the retry would succeed.) The row is removed again
 * in afterEach.
 */
function takeUsernameAtInsert(string $username): void
{
    config(['database.connections.p208_other' => config('database.connections.'.config('database.default'))]);
    DB::purge('p208_other');
    $armed = true;
    User::creating(function (User $user) use (&$armed, $username): void {
        if ($armed && $user->username === $username) {
            $armed = false;
            DB::connection('p208_other')->table('users')->insert(['username' => $username, 'display_name' => 'Early', 'created_at' => now(), 'updated_at' => now()]);
        }
    });
}

afterEach(function () {
    if (array_key_exists('p208_other', config('database.connections'))) {
        DB::connection('p208_other')->table('users')->where('display_name', 'Early')->delete();
        DB::purge('p208_other');
    }
});

it('answers 422 on username, not 500, when the chosen name is taken during the redemption', function () {
    $invitation = reserveRedeemInvitation();
    takeUsernameAtInsert('kim');

    $this->from("/invite/{$invitation}")->post("/invite/{$invitation}/password", redemptionForm('Kim'))
        ->assertRedirect("/invite/{$invitation}")
        ->assertSessionHasErrors(['username' => __('invitations.redeem.username_taken')]);

    expect(Invitation::query()->findOrFail($invitation)->redeemed_at)->toBeNull()
        ->and(User::query()->where('username', 'kim')->count())->toBe(1)
        ->and(User::query()->where('username', 'kim')->value('display_name'))->toBe('Early')
        ->and(DB::table('identities')->count())->toBe(0);
});

it('answers a JSON request with 422 and the field, and keeps the reservation for a second name', function () {
    $invitation = reserveRedeemInvitation();
    takeUsernameAtInsert('kim');

    $this->postJson("/invite/{$invitation}/password", redemptionForm('kim'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username']);

    // Still reserved by this session, still unused: the person picks another name and gets in.
    $this->post("/invite/{$invitation}/password", redemptionForm('kim-2'))->assertRedirect();

    expect(Invitation::query()->findOrFail($invitation)->redeemed_at)->not->toBeNull()
        ->and(User::query()->where('username', 'kim-2')->exists())->toBeTrue();
});

it('names the reason in the log without the name', function () {
    $invitation = reserveRedeemInvitation();
    takeUsernameAtInsert('kim');

    $this->post("/invite/{$invitation}/password", redemptionForm('kim'));

    $entry = DB::table('audit_entries')->where('action', 'invitation.redeem')->where('outcome', 'denied')->orderByDesc('id')->first();
    expect($entry)->not->toBeNull()
        ->and(json_encode($entry))->toContain('username_taken')->not->toContain('kim');
});

it('throws UsernameTaken from the service and leaves the invitation open', function () {
    $service = app(InvitationService::class);
    $issued = $service->issue(Actor::user($this->operator));
    $reservation = $service->reserve($issued->plainToken, '192.0.2.1');
    User::factory()->create(['username' => 'kim']);
    $claim = new IdentityClaim(LoginMethod::Password, 'local', (string) $reservation->accountId, username: 'kim', displayName: 'kim', usernameChosen: true);

    expect(fn () => $service->complete($reservation, $claim, FirstFactor::password('a-long-password-1'), '192.0.2.1'))
        ->toThrow(UsernameTaken::class);

    $open = Invitation::query()->findOrFail($issued->invitation->getKey());
    expect($open->redeemed_at)->toBeNull()
        ->and(DB::table('invitations')->where('id', $open->getKey())->value('reservation_hash'))->toBe($reservation->hash());

    $other = new IdentityClaim(LoginMethod::Password, 'local', (string) $reservation->accountId, username: 'kim-2', displayName: 'kim-2', usernameChosen: true);
    expect($service->complete($reservation, $other, FirstFactor::password('a-long-password-1'), '192.0.2.1')->user->username)->toBe('kim-2');
});

it('keeps a name that came from a provider flowing as before: derived, never refused', function () {
    $service = app(InvitationService::class);
    User::factory()->create(['username' => 'sam']);
    $issued = $service->issue(Actor::user($this->operator));

    $redeemed = $service->redeem($issued->plainToken, new IdentityClaim(LoginMethod::Oidc, 'example', 'sub-derive', 'sam', null, 'Sam'), '192.0.2.2');

    expect($redeemed->user->username)->toBe('sam2');
});

it('normalises Sam to sam, refuses sAm the second time and signs in as SAM', function () {
    $first = reserveRedeemInvitation();
    $this->post("/invite/{$first}/password", redemptionForm('Sam'))->assertRedirect();

    expect(User::query()->where('username', 'sam')->exists())->toBeTrue()
        ->and(User::query()->where('username', 'Sam')->exists())->toBeFalse();

    auth()->logout();
    $this->flushSession();
    $second = reserveRedeemInvitation();
    $this->from("/invite/{$second}")->post("/invite/{$second}/password", redemptionForm('sAm'))
        ->assertRedirect("/invite/{$second}")->assertSessionHasErrors('username');

    expect(User::query()->where('username', 'sam')->count())->toBe(1)
        ->and(Invitation::query()->findOrFail($second)->redeemed_at)->toBeNull();

    auth()->logout();
    $this->flushSession();
    $this->post('/login', ['login' => 'SAM', 'password' => 'a-long-password-1'])->assertRedirect();
    $this->assertAuthenticatedAs(User::query()->where('username', 'sam')->firstOrFail());
});
