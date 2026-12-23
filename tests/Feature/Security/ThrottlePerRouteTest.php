<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Route;

// `throttle:N,M` keyed a signed-in person by the person alone, so all routes shared one counter: polls of one
// route used up the tries of another (PR 281, e2e live-status: 429 on a registration with nothing registered).

beforeEach(function () {
    Route::middleware('web')->group(function () {
        Route::get('/_probe/throttle-a', fn () => 'a')->middleware('throttle:2,1')->name('probe.throttle-a');
        Route::get('/_probe/throttle-b', fn () => 'b')->middleware('throttle:2,1')->name('probe.throttle-b');
    });
});

it('gives a signed-in person a counter for each route', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/throttle-a')->assertOk();
    $this->get('/_probe/throttle-a')->assertOk();
    $this->get('/_probe/throttle-a')->assertStatus(429);

    // The other route was not used: its two tries are still there.
    $this->get('/_probe/throttle-b')->assertOk();
    $this->get('/_probe/throttle-b')->assertOk();
    $this->get('/_probe/throttle-b')->assertStatus(429);
});

it('keeps the counter of a person apart from that of another person', function () {
    $this->actingAs(User::factory()->create());
    $this->get('/_probe/throttle-a')->assertOk();
    $this->get('/_probe/throttle-a')->assertOk();
    $this->get('/_probe/throttle-a')->assertStatus(429);

    $this->actingAs(User::factory()->create());
    $this->get('/_probe/throttle-a')->assertOk();
});

it('lets a visitor without a session keep sharing what an address may try across routes', function () {
    $this->get('/_probe/throttle-a')->assertOk();
    $this->get('/_probe/throttle-a')->assertOk();

    // A second route is no second chance for a guess from the same address.
    $this->get('/_probe/throttle-b')->assertStatus(429);
});
