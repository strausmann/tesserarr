<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Models\User;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The self-test page (task 23, Status.dc.html): the checks of the console
| command for an operator, behind status.view, read-only.
*/

it('shows every check with its status and code to a signed-in operator', function () {
    config(['queue.default' => 'database']);
    app(Heartbeat::class)->beat('scheduler');

    $this->actingAs(User::factory()->operator()->create())->get('/admin/selftest')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/SelfTest')
        ->has('checks', 10)
        ->where('checks.0.id', 'database')->where('checks.0.status', 'ok')
        ->where('checks.3.id', 'scheduler')->where('checks.3.status', 'ok')
        ->where('checks.2.id', 'worker')->where('checks.2.code', 'never')
        ->where('status', 'fail')
        ->has('checked_at'));
});

it('refuses an account without status.view and a visitor', function () {
    $this->get('/admin/selftest')->assertRedirect('/login');

    $this->actingAs(User::factory()->withRole(Roles::USER)->create())->get('/admin/selftest')->assertForbidden();
});

it('sends no address, path or key to the page', function () {
    config(['broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.options.host' => 'reverb.internal.example']);

    $response = $this->actingAs(User::factory()->operator()->create())->get('/admin/selftest');
    $props = json_encode($response->viewData('page')['props']['checks'], JSON_THROW_ON_ERROR);

    expect($props)->not->toContain('reverb.internal.example')->not->toContain(base_path())->not->toContain((string) config('app.key'));
});

it('changes nothing by being opened', function () {
    $operator = User::factory()->operator()->create();
    $before = [DB::table('audit_entries')->count(), DB::table('users')->count()];

    $this->actingAs($operator)->get('/admin/selftest')->assertOk();

    expect([DB::table('audit_entries')->count(), DB::table('users')->count()])->toBe($before);
});
