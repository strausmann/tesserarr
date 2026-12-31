<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\Header\HeaderSignIn;
use App\Identity\Header\HeaderSignInFailed;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\Plex\PlexPinFlow;
use App\Identity\Plex\PlexSignIn;
use App\Identity\Plex\PlexSignInFailed;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;

/*
| An account made through Plex or the header sign-in must not escape the check of an operator who switches the method
| off at the same time (#222, Codex review): the redemption takes the shared lock of the method and re-checks that the
| method is on; the operator holds it exclusively. Mutual exclusion itself is PostgreSQL's; what is shown here is
| that each side takes its lock in the right mode and that a redemption after the switch is refused.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    config(['database.connections.p222_other' => config('database.connections.'.config('database.default'))]);
    DB::purge('p222_other');
});

afterEach(fn () => DB::purge('p222_other'));

/** Can another connection take the lock of the guard in the given mode right now? (It lets go again at once.) */
function guardLockFree(bool $exclusive): bool
{
    $conn = DB::connection('p222_other');
    $take = $exclusive ? 'pg_try_advisory_lock' : 'pg_try_advisory_lock_shared';
    $give = $exclusive ? 'pg_advisory_unlock' : 'pg_advisory_unlock_shared';
    $got = (bool) $conn->scalar("select {$take}(hashtext(?))", [LoginMethodGuard::GLOBAL_LOCK]);
    if ($got) {
        $conn->scalar("select {$give}(hashtext(?))", [LoginMethodGuard::GLOBAL_LOCK]);
    }

    return $got;
}

it('holds the lock of the guard exclusively while an operator switches Plex off', function () {
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $seen = [];

    app(LoginMethodGuard::class)->assertNoneLockedOut('plex', null, function () use (&$seen): void {
        $seen[] = guardLockFree(exclusive: false);
    });

    // Not during the change (it comes first), but after it, for the rest of the transaction: nobody gets in shared.
    expect($seen)->toBe([true])->and(guardLockFree(exclusive: false))->toBeFalse();
});

/** The first sign-in with an invitation through `plex` or `header`, as its callback makes it. */
function redeemThrough(string $method, string $token): void
{
    $method === 'plex'
        ? app(PlexSignIn::class)->complete(new IdentityClaim(LoginMethod::Plex, 'plex', '4711'), PlexPinFlow::REDEEM, $token, '192.0.2.1')
        : app(HeaderSignIn::class)->complete(new IdentityClaim(LoginMethod::Header, 'header:remote-user-id', 'subject-9'), $token, '192.0.2.1');
}

it('takes the shared lock of the guard after the account rows of a redemption and keeps it', function (string $method) {
    // An operator who switches the method off holds his own row and then waits for the guard exclusively; a redemption
    // of his own invitation that held the guard while it waited for that row would close a circle (ADR-0035).
    app(Settings::class)->set("login.{$method}.enabled", true, Actor::cli('test'));
    $issued = app(InvitationService::class)->issue(Actor::user($this->operator));
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    redeemThrough($method, $issued->plainToken);

    $row = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users"') && str_contains($sql, 'for share'));
    $guard = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock_shared'));
    expect($row)->not->toBeFalse()->and($guard)->not->toBeFalse()->and($row)->toBeLessThan($guard)
        // Others may share it, an operator (exclusive) has to wait.
        ->and(guardLockFree(exclusive: false))->toBeTrue()->and(guardLockFree(exclusive: true))->toBeFalse();
})->with(['plex', 'header']);

it('rolls a redemption back when the method goes off while it runs', function (string $method, string $failure) {
    app(Settings::class)->set("login.{$method}.enabled", true, Actor::cli('test'));
    $issued = app(InvitationService::class)->issue(Actor::user($this->operator));
    User::creating(function () use ($method): void {
        app(Settings::class)->set("login.{$method}.enabled", false, Actor::cli('test'));
    });

    expect(fn () => redeemThrough($method, $issued->plainToken))->toThrow($failure);

    expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_at)->toBeNull()
        ->and(DB::table('identities')->count())->toBe(0);
})->with([['plex', PlexSignInFailed::class], ['header', HeaderSignInFailed::class]]);

it('holds the shared lock of the guard while a self-service removal counts', function () {
    $user = User::factory()->withRole(Roles::USER)->create();
    $before = guardLockFree(exclusive: true);

    app(LoginMethodGuard::class)->assertKeepsOne($user, fn () => null);

    // Nothing to remove here: only the locks matter. Held shared until the transaction ends (the test's own).
    expect($before)->toBeTrue()->and(guardLockFree(exclusive: true))->toBeFalse()->and(guardLockFree(exclusive: false))->toBeTrue();
});

it('holds the shared lock of the guard while an account links Plex, and refuses once Plex is off', function () {
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create();
    $intent = LinkIntent::unguarded(fn () => LinkIntent::query()->create([
        'user_id' => $user->id, 'session_id_hash' => hash('sha256', 'x'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 't'), 'expires_at' => now()->addMinutes(5),
    ]));
    $seen = null;
    Identity::creating(function () use (&$seen): void {
        $seen ??= guardLockFree(exclusive: true);
    });

    app(IdentityLinker::class)->link($user, $intent, new IdentityClaim(LoginMethod::Plex, 'plex', '4712'));

    expect($seen)->toBeFalse();

    app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test'));
    $other = LinkIntent::unguarded(fn () => LinkIntent::query()->create([
        'user_id' => $user->id, 'session_id_hash' => hash('sha256', 'y'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 'u'), 'expires_at' => now()->addMinutes(5),
    ]));
    expect(fn () => app(IdentityLinker::class)->link(User::factory()->create(), $other, new IdentityClaim(LoginMethod::Plex, 'plex', '4713')))
        ->toThrow(LinkRefused::class);
});

it('refuses a Plex redemption once the method is off, and keeps the invitation', function () {
    $issued = app(InvitationService::class)->issue(Actor::user($this->operator));
    app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test'));

    expect(fn () => app(PlexSignIn::class)->complete(new IdentityClaim(LoginMethod::Plex, 'plex', '4711'), PlexPinFlow::REDEEM, $issued->plainToken, '192.0.2.1'))
        ->toThrow(PlexSignInFailed::class);

    expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_at)->toBeNull()
        ->and(DB::table('identities')->count())->toBe(0);
});

it('refuses a header redemption once the method is off, and keeps the invitation', function () {
    $issued = app(InvitationService::class)->issue(Actor::user($this->operator));
    app(Settings::class)->set('login.header.enabled', false, Actor::cli('test'));

    expect(fn () => app(HeaderSignIn::class)->complete(new IdentityClaim(LoginMethod::Header, 'header:remote-user-id', 'subject-9'), $issued->plainToken, '192.0.2.1'))
        ->toThrow(HeaderSignInFailed::class);

    expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_at)->toBeNull();
});

it('locks the row of the account before it takes the shared lock of the guard when it links', function () {
    // An operator who writes a setting holds a key-share lock on his own row (updated_by) and then waits for the guard
    // exclusively. A link of his own account that held the guard shared while it waited for FOR UPDATE on that row would
    // close a circle (Codex, #276). A deadlock needs two sessions; the order of the two statements is what rules it out.
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create();
    $intent = LinkIntent::unguarded(fn () => LinkIntent::query()->create([
        'user_id' => $user->id, 'session_id_hash' => hash('sha256', 'x'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 't'), 'expires_at' => now()->addMinutes(5),
    ]));
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(IdentityLinker::class)->link($user, $intent, new IdentityClaim(LoginMethod::Plex, 'plex', '4712'));

    $row = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users"') && str_contains($sql, 'for update'));
    $guard = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock_shared'));
    expect($row)->not->toBeFalse()->and($guard)->not->toBeFalse()->and($row)->toBeLessThan($guard);
});
