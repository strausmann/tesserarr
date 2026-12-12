<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;

/*
| An account that needs a second factor never removes its last one, also not
| with two sessions removing one passkey each at once (Codex review of task
| 12): KeepRequiredSecondFactor counts and lets the removal run under the
| account row. A second connection holds that row (FOR NO KEY UPDATE, which a
| plain delete of a passkey would not wait for); the removal waits for it.
*/

// The truncation of the concurrency suite also empties the roles.
beforeEach(fn () => (new RolesSeeder)->run());

it('counts the factors and removes one only under the account row', function () {
    $operator = User::factory()->operator()->create();
    $kept = $operator->passkeys()->forceCreate(['user_id' => $operator->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$operator->id, 'credential' => []]);
    $gone = $operator->passkeys()->forceCreate(['user_id' => $operator->id, 'name' => 'Laptop', 'credential_id' => 'laptop-'.$operator->id, 'credential' => []]);
    config(['database.connections.pgsql_other' => config('database.connections.pgsql')]);
    $other = DB::connection('pgsql_other');
    $other->beginTransaction();
    $other->select('select id from users where id = ? for no key update', [$operator->id]);

    try {
        DB::statement("set lock_timeout = '300ms'");
        $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::RemovePasskey))
            ->deleteJson(route('passkey.destroy', $gone))->assertServerError();
    } finally {
        $other->rollBack();
        DB::statement('set lock_timeout = 0');
    }

    expect($operator->passkeys()->count())->toBe(2);
    $this->withSession(confirmedFor($operator, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', $gone))->assertSuccessful();
    $this->withSession(confirmedFor($operator, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', $kept))->assertStatus(422);
});
