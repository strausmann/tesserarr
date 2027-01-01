<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\WebStatementTimeout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
| A statement of a web request has a time limit (ADR-0045); the request that runs into it answers that it took too
| long instead of failing. Command line processes have none.
*/

it('limits the statements of web processes only', function (string $sapi, string $shown) {
    config(['database.connections.limited' => [
        ...config('database.connections.pgsql'),
        'server_options' => WebStatementTimeout::serverOptions($sapi),
    ]]);

    expect(DB::connection('limited')->scalar('show statement_timeout'))->toBe($shown);
    DB::purge('limited');
})->with([
    'the web server of the image' => ['frankenphp', '20s'],
    'the development server' => ['cli-server', '20s'],
    'migrations, queue workers, scheduler, restore' => ['cli', '0'],
]);

it('sets no limit on the connection of a command line process', function () {
    expect(config('database.connections.pgsql.server_options'))->toBe([])
        ->and(DB::scalar('show statement_timeout'))->toBe('0');
});

beforeEach(function () {
    $slow = static function (): void {
        // A transaction of its own, so that the rest of the request still has a connection to work with.
        DB::transaction(static function (): void {
            DB::statement('set local statement_timeout = 20');
            DB::select('select pg_sleep(1)');
        });
    };
    Route::middleware('web')->group(function () use ($slow): void {
        Route::get('_test/slow', $slow);
        Route::post('_test/slow', $slow);
    });
});

it('answers a request as JSON that it took too long', function () {
    $this->getJson('/_test/slow')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '30')
        ->assertExactJson(['error' => 'too_slow', 'message' => __('request.too_slow')]);
});

it('answers a page that was only read with a page that says so', function () {
    $this->get('/_test/slow')->assertStatus(503)->assertSee(__('request.too_slow'))->assertHeader('Retry-After', '30');
});

it('sends a form back with the message', function () {
    $this->from('/account')->post('/_test/slow')
        ->assertStatus(303)
        ->assertRedirect('/account')
        ->assertSessionHasErrors(['busy' => __('request.too_slow')]);
});

it('limits how often the page of shared media is asked for', function () {
    $friend = catalogFriend();

    $this->actingAs($friend)->get('/shared')->assertOk()->assertHeader('X-RateLimit-Limit', '120');
});
