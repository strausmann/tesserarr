<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Runtime\RequiredSecrets;
use Illuminate\Config\Repository;
use Symfony\Component\Process\Process;

// An instance does not start with a secret that is empty or still the
// CHANGE_ME of deploy/env.example.

/** @param  array<string, mixed>  $changes */
function secretsConfig(array $changes = []): Repository
{
    $config = new Repository([
        'app' => ['key' => 'base64:app'],
        'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['driver' => 'pgsql', 'password' => 'db', 'url' => null]]],
        'broadcasting' => ['default' => 'reverb', 'connections' => ['reverb' => ['app_id' => 'id', 'key' => 'key', 'secret' => 'secret']]],
        'tesserarr' => ['pii' => ['key' => 'base64:pii', 'blind_index_key' => 'base64:index']],
    ]);
    foreach ($changes as $key => $value) {
        $config->set($key, $value);
    }

    return $config;
}

it('accepts a configuration with every secret set', function () {
    expect(RequiredSecrets::unset(secretsConfig()))->toBe([]);
});

it('names the variable that is empty or still CHANGE_ME', function (string $key, string $variable, ?string $value) {
    expect(RequiredSecrets::unset(secretsConfig([$key => $value])))->toBe([$variable]);
})->with([
    ['app.key', 'APP_KEY'],
    ['tesserarr.pii.key', 'TESSERARR_PII_KEY'],
    ['tesserarr.pii.blind_index_key', 'TESSERARR_BLIND_INDEX_KEY'],
    ['database.connections.pgsql.password', 'DB_PASSWORD'],
    ['broadcasting.connections.reverb.app_id', 'REVERB_APP_ID'],
    ['broadcasting.connections.reverb.key', 'REVERB_APP_KEY'],
    ['broadcasting.connections.reverb.secret', 'REVERB_APP_SECRET'],
])->with(['CHANGE_ME' => 'CHANGE_ME', 'empty' => '', 'missing' => null]);

it('asks for no Reverb secret without Reverb, and for no password with a database URL', function () {
    $config = secretsConfig([
        'broadcasting.default' => 'null',
        'broadcasting.connections.reverb.key' => '',
        'database.connections.pgsql.url' => 'pgsql://u:p@host/db',
        'database.connections.pgsql.password' => '',
    ]);

    expect(RequiredSecrets::unset($config))->toBe([]);
});

it('stops a production instance at start and names the variable', function (string $environment, bool $stops) {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:migrate', '--lock-timeout=1'], base_path(), [
        'APP_ENV' => $environment,
        'DB_PASSWORD' => config('database.connections.pgsql.password'),
        'BROADCAST_CONNECTION' => 'reverb',
        'REVERB_APP_ID' => 'tesserarr',
        'REVERB_APP_KEY' => 'CHANGE_ME',
        'REVERB_APP_SECRET' => 'set',
    ], null, 60);

    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    if ($stops) {
        expect($process->getExitCode())->not->toBe(0)->and($output)->toContain('REVERB_APP_KEY')->toContain('CHANGE_ME');
    } else {
        expect($output)->not->toContain('REVERB_APP_KEY');
    }
})->with([
    'production' => ['production', true],
    'local' => ['local', false],
]);
