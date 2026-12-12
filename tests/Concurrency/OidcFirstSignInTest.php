<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\Identity;
use App\Identity\Oidc\OidcProvider;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| Two first sign-ins of the same OIDC identity at the same moment (Go audit
| #5.3, task 13): both find no identity and pass the barrier
| `identity.create`; one binds it (auto-link), the other finds the identity
| the first made under the account lock and signs in as that account. No
| error, one identity, one auto-link.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('oidc_providers')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('signs in the loser of a concurrent first oidc login as the existing user', function () {
    $user = User::factory()->withRole(Roles::USER)->withConfirmedEmail('sam@example.org')->create();
    withConfirmedTotp($user);
    $provider = OidcProvider::query()->create([
        'slug' => 'home', 'display_name' => 'Home', 'issuer' => 'https://idp.example.org/', 'client_id' => 'c',
        'client_secret' => 's', 'enabled' => true, 'auto_link_by_verified_email' => true,
    ]);

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'identity.create', 'scenario' => 'CreateIdentity', 'args' => [(string) $provider->id, 'same-subject', 'sam@example.org']],
        ['point' => 'identity.create', 'scenario' => 'CreateIdentity', 'args' => [(string) $provider->id, 'same-subject', 'sam@example.org']],
    ]);

    expect(array_map(fn (array $r) => $r['result']['outcome'] ?? 'error: '.$r['error'], $results))->each->toBe('ok')
        ->and(array_unique(array_column(array_column($results, 'result'), 'user')))->toBe([$user->id])
        ->and(array_values(array_filter(array_column(array_column($results, 'result'), 'linked'))))->toHaveCount(1)
        ->and(Identity::query()->count())->toBe(1);
});
