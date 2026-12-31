<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\OidcProviderLogos;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Linking an OIDC account locks the row of the provider first and the account
| after it (OidcSignIn::link). A change of the provider takes them in the same
| order, or two sessions of one operator can deadlock.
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
