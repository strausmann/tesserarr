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
    DB::table('link_intents')->delete();
    DB::table('oidc_providers')->delete();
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

it('refuses the second account with taken, not an error, when two accounts bind one subject at once', function () {
    // Both lookups miss at the barrier `identity.link`; the unique index on (method, provider_key, subject)
    // lets one insert win, and the other must come back as LinkRefused::TAKEN (the catch in IdentityLinker::link).
    User::factory()->create(['username' => 'race-first-owner']);
    User::factory()->create(['username' => 'race-second-owner']);
    $provider = oidcProvider();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'identity.link', 'scenario' => 'LinkIdentity', 'args' => ['race-first-owner', (string) $provider->id, 'contested-subject']],
        ['point' => 'identity.link', 'scenario' => 'LinkIdentity', 'args' => ['race-second-owner', (string) $provider->id, 'contested-subject']],
    ]);

    $outcomes = collect($results)->pluck('result.outcome')->sort()->values()->all();
    $winner = Identity::query()->sole();
    $refused = collect($results)->first(fn (array $r) => ($r['result']['outcome'] ?? '') !== 'ok');
    $loserName = $winner->user->username === 'race-first-owner' ? 'race-second-owner' : 'race-first-owner';

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($outcomes)->toBe(['ok', 'refused: taken'])
        ->and(Identity::query()->count())->toBe(1)
        ->and($winner->subject)->toBe('contested-subject')
        // The refusal and the log name nobody.
        ->and(json_encode($refused))->not->toContain('race-first-owner')->not->toContain('race-second-owner')
        ->and(DB::table('audit_entries')->where('action', 'identity.linked')->count())->toBe(1)
        ->and(DB::table('audit_entries')->where('action', 'identity.linked')->where('subject_id', User::query()->where('username', $loserName)->value('id'))->count())->toBe(0);
});
