<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Security\SecurityHeaders;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->pgsql = config('database.connections.pgsql');
});

afterEach(function () {
    config(['database.connections.pgsql' => $this->pgsql]);
    DB::purge('pgsql');
});

it('reports 200 on /up when the database answers', function () {
    $this->get('/up')->assertOk();
});

it('reports 500 on /up when the database is unreachable', function () {
    config([
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => closedLocalPort(),
    ]);
    DB::purge('pgsql');

    $this->get('/up')->assertStatus(500);
});

it('answers /up in plain text that loads nothing, with the data policy', function () {
    $response = $this->get('/up')->assertOk();

    // The framework page loads fonts from other hosts and writes an inline style; a browser opening /up
    // under the policy of ADR-0023 would see four blocked requests (review of PR 281, M2).
    expect($response->getContent())->toBe('ok')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->headers->get('Content-Security-Policy'))->toBe(SecurityHeaders::DATA_POLICY);
});

it('says 500 and nothing about the reason when the database is unreachable', function () {
    config([
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => closedLocalPort(),
    ]);
    DB::purge('pgsql');

    $response = $this->get('/up')->assertStatus(500);

    expect($response->getContent())->toBe('unhealthy');
});
