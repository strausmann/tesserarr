<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\OidcProviderLogos;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| An account is taken back (a lock or a recovery holds its row, not yet
| committed) while a request of its old session, already past its checks,
| writes. The write must wait at the account row (App\Mfa\LiveSession) and
| then be ended: nothing is stored.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('oidc_provider_logos')->delete();
    DB::table('oidc_providers')->delete();
    DB::table('mail_accounts')->delete();
    DB::table('app_settings')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('stores nothing for a session whose account is taken back meanwhile', function (string $write, Closure $unchanged) {
    // With a hold of a restore on its mail, set here: the child that writes must not wait for the row before its barrier.
    User::factory()->operator()->create(['username' => 'taken-back', 'mail_held_at' => now()]);
    app(OidcProviderLogos::class)->put(oidcProvider(), oidcLogoBytes(), 'image/png');

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'session.epoch', 'scenario' => 'TakeBackUncommitted', 'args' => ['taken-back']],
        ['point' => 'session.epoch', 'scenario' => 'WriteWhileSignedIn', 'args' => ['taken-back', $write]],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($results[0]['result']['waited'])->toBeTrue('the write did not wait at the account row')
        ->and($results[1]['result']['stored'])->toBeFalse()
        ->and($unchanged())->toBeTrue();
})->with([
    'the PGP key' => ['pgp', fn () => User::query()->where('username', 'taken-back')->value('pgp_public_key') === null],
    'the end of a hold on mail' => ['release', fn () => User::query()->where('username', 'taken-back')->value('mail_held_at') !== null],
    'the mail server' => ['mail', fn () => DB::table('mail_accounts')->whereNotNull('smtp_host')->doesntExist()],
    'a general setting' => ['general', fn () => DB::table('app_settings')->doesntExist()],
    'a sign-in provider' => ['provider', fn () => DB::table('oidc_provider_logos')->exists()],
]);
