<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJob;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;

/*
| "Test connection" of typed values through a satellite makes the satellite send its own key to that address. The job
| is queued only for a sign-in that still stands (ADR-0035).
*/

it('queues no job of a draft test for a sign-in that ends while the request runs', function () {
    $operator = User::factory()->operator()->create();
    $satellite = Satellite::query()->create(['name' => 'NAS', 'capabilities' => ['syncthing_check']]);
    $armed = true;
    Event::listen(TransactionBeginning::class, function () use (&$armed, $operator): void {
        if ($armed) {
            $armed = false;
            SignInEpoch::raise(User::query()->findOrFail($operator->id));
        }
    });

    $this->actingAs($operator, 'web')->withSession(confirmedFor($operator, SecurityAction::SatelliteConnection))
        ->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/connections/test', ['kind' => 'syncthing', 'base_url' => 'http://st.example.invalid:8384', 'via_satellite_id' => $satellite->id])
        ->assertStatus(401);

    expect($armed)->toBeFalse()->and(SatelliteJob::query()->count())->toBe(0);
});
