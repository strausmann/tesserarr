<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProviderLogos;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The order of the row locks (ADR-0025, ADR-0035). Linking an OIDC account locks the row of the provider first and the
| account after it (OidcSignIn::link). A change of the provider takes them in the same order, or two sessions of one
| operator can deadlock.
*/

/** @return list<string> the row locks of the request in the order they were taken, as `table` */
function rowLocksDuring(Closure $request): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(oidc_providers|users)" .*for (update|share|no key update)/', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });
    $request();

    return $locks;
}

it('locks the provider before the account of who changes it', function ($request) {
    $operator = User::factory()->operator()->create();
    $provider = oidcProvider('ordered');
    app(OidcProviderLogos::class)->put($provider, oidcLogoBytes(), 'image/png');
    $as = fn () => test()->actingAs($operator, 'web')->withSession(confirmedFor($operator, ...SecurityAction::cases()));

    $locks = rowLocksDuring(fn () => $request($as(), '/settings/sign-in/oidc/'.$provider->id)->assertSessionHasNoErrors());

    expect($locks)->not->toBeEmpty()
        ->and($locks[0])->toBe('oidc_providers')
        ->and($locks)->toContain('users');
})->with([
    'changing it' => [fn () => fn ($as, string $url): TestResponse => $as->put($url, oidcForm(['slug' => 'ordered', 'display_name' => 'Renamed']))],
    'removing it' => [fn () => fn ($as, string $url): TestResponse => $as->delete($url)],
    'setting its logo' => [fn () => fn ($as, string $url): TestResponse => $as
        ->withHeaders(['Content-Type' => 'multipart/form-data; boundary=tesserarr', 'Content-Length' => '1024'])
        ->post($url.'/logo', ['logo' => oidcLogoUpload(oidcLogoBytes())])],
    'removing its logo' => [fn () => fn ($as, string $url): TestResponse => $as->delete($url.'/logo')],
]);

it('takes the rows of a redeemed recovery link in id order, a signed-in third account with them', function () {
    // The third account has the lowest id: its row taken after the target's, when the accesses are ended, would be
    // out of order, and another change of both accounts could deadlock with the redemption.
    $third = User::factory()->create();
    $target = User::factory()->create();
    $operator = User::factory()->operator()->create();
    $target->createToken('script', ['catalog.browse']);
    $link = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target)->plainToken;
    $this->actingAs($third);
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked): void {
        if (preg_match('/from "users" where "id" = \? .*for (update|share|no key update)/', $query->sql) === 1) {
            $locked[] = (int) $query->bindings[0];
        }
    });

    app(InvitationService::class)->redeem($link, new IdentityClaim(LoginMethod::Plex, 'plex', '900'), '192.0.2.1');

    $first = array_values(array_unique($locked));
    expect($first)->toBe([$third->id, $target->id, $operator->id])
        ->and($target->tokens()->count())->toBe(0);
});
