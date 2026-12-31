<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;

/*
| A write that waits for a lock longer than allowed (lock_timeout) ends with a message, not with an error page, and
| stores nothing (ADR-0035). The one place for it is the exception handler (bootstrap/app.php).
*/

beforeEach(function () {
    config(['database.connections.busy_other' => config('database.connections.'.config('database.default'))]);
    DB::purge('busy_other');
    $this->operator = User::factory()->operator()->create();
});

afterEach(fn () => DB::purge('busy_other'));

/** Another connection holds the advisory lock of $name until the test ends. */
function heldElsewhere(string $name): ConnectionInterface
{
    $other = DB::connection('busy_other');
    $other->select('select pg_advisory_lock(hashtext(?))', [$name]);

    return $other;
}

it('brings the form of the mail server back with a message when its lock stays taken', function () {
    // The lock of the mail account, as a long token refresh of the worker holds it; the wait is its real limit.
    heldElsewhere('mail_account:1');

    $this->actingAs($this->operator, 'web')->withSession(confirmedFor($this->operator, ...SecurityAction::cases()))
        ->from('/settings/mail')
        ->put('/settings/mail/smtp', ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org'])
        ->assertStatus(303)->assertRedirect('/settings/mail')->assertSessionHasErrors(['busy' => __('request.busy')]);

    expect(DB::table('mail_accounts')->whereNotNull('smtp_host')->doesntExist())->toBeTrue();
});

it('answers the app API with 503 and the same message', function () {
    RouteFacade::middleware('session-api')->post('api/v1/app/_busy', fn () => DB::transaction(function () {
        DB::select("select set_config('lock_timeout', '100', true)");
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['busy-probe']);
    }));
    heldElsewhere('busy-probe');

    $this->actingAs($this->operator, 'web')->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/_busy')
        ->assertStatus(503)->assertHeader('Retry-After', '5')->assertExactJson(['error' => 'busy', 'message' => __('request.busy')]);
});
