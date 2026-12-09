<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| An account with exactly two ways in, one passkey and one identity, loses
| both at once: one session deletes the passkey, another unlinks the
| identity. Both changes are made before either process counts
| (barrier `login-methods.check`); the advisory lock in
| LoginMethodGuard::assertKeepsOne must serialise the counts, so exactly one
| removal wins and one way in stays.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('passkeys')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('keeps one sign-in method when a passkey deletion and an unlink race', function () {
    $user = User::factory()->create(['username' => 'race-ways', 'password' => null]);
    $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$user->id, 'credential' => []]);
    $provider = oidcProvider();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'race-sub'), AttachReason::Invited);

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DeletePasskey', 'args' => ['race-ways']],
        ['point' => 'login-methods.check', 'scenario' => 'UnlinkIdentity', 'args' => ['race-ways']],
    ]);

    $left = $user->passkeys()->count() + Identity::query()->where('user_id', $user->id)->count();

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.removed')->sort()->values()->all())->toBe([false, true])
        ->and($left)->toBe(1);
});
