<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Broadcasting\ConnectionTestProgress;
use App\Broadcasting\ConnectionTestStepStarted;
use App\Broadcasting\LiveStamp;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/*
| The stamp of the announcements (LiveStamp): a page compares the stamp it was read with to the one the channel
| authorisation answers with, and asks once when they differ. Between the two, an announcement is lost to the page.
*/

beforeEach(function () {
    Cache::forget(LiveStamp::KEY);
});

it('counts up from nothing', function () {
    expect(LiveStamp::current())->toBe(0);

    LiveStamp::bump();
    LiveStamp::bump();

    expect(LiveStamp::current())->toBe(2);
});

it('counts each of the announcements a page can receive', function () {
    config(['broadcasting.default' => 'null']);
    // The listener is there for each of them.
    foreach (LiveStamp::EVENTS as $class) {
        expect(Event::hasListeners($class))->toBeTrue($class);
    }

    // And it counts when one is announced (the others wait for the commit of their transaction, which a test does not have).
    foreach ([new ConnectionTestProgress(1, 2), new ConnectionTestStepStarted(1, 2)] as $i => $event) {
        event($event);
        expect(LiveStamp::current())->toBe($i + 1, $event::class);
    }
});

it('lists every announcement of the namespace, so a new one cannot be forgotten', function () {
    $found = [];
    foreach (glob(app_path('Broadcasting/*.php')) ?: [] as $file) {
        $class = 'App\\Broadcasting\\'.basename($file, '.php');
        if (class_exists($class) && is_subclass_of($class, ShouldBroadcast::class)) {
            $found[] = $class;
        }
    }

    expect($found)->not->toBeEmpty();
    expect(array_diff($found, LiveStamp::EVENTS))->toBe([]);
});

it('gives the page the stamp it is read with', function () {
    LiveStamp::bump();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k']);

    $this->withoutVite()->actingAs(User::factory()->operator()->create())->get('/status')
        ->assertInertia(fn ($page) => $page->where('live.stamp', LiveStamp::current()));
    expect(LiveStamp::current())->toBe(1);
});

it('adds the stamp to an accepted authorisation and to nothing else', function () {
    LiveStamp::bump();
    $ask = ['socket_id' => '1234.5678', 'channel_name' => 'private-status'];

    $accepted = $this->actingAs(User::factory()->operator()->create())->post('/broadcasting/auth', $ask)->assertOk();
    expect($accepted->json('stamp'))->toBe(1)->and($accepted->json('auth'))->toStartWith('tesserarr-test-key:');

    $refused = $this->actingAs(User::factory()->withRole(Roles::USER)->create())->post('/broadcasting/auth', $ask)->assertForbidden();
    expect($refused->getContent())->not->toContain('stamp');
});
