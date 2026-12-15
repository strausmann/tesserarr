<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Support\Env;
use Spatie\Permission\Models\Role;

/*
| The private channels of the live interface (task 22): `private-status` needs
| `status.view`, `private-satellites` needs `satellites.manage`. The channel
| callback asks the Authorizer, like every route. The test driver is `reverb`
| (phpunit.xml) with test keys: the `null` driver skips the callbacks and would
| let every one of these pass.
*/

function channelAsk(string $channel): array
{
    return ['socket_id' => '1234.5678', 'channel_name' => 'private-'.$channel];
}

/** A built-in role with one more permission than "user" has, so the denial is about that permission only. */
function userWith(string ...$permissions): User
{
    $role = Role::query()->create(['name' => 'live-'.uniqid(), 'guard_name' => Roles::GUARD]);
    $role->givePermissionTo($permissions);

    return User::factory()->withRole($role->name)->create();
}

it('denies subscribing to private-status without status.view', function () {
    $user = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($user)->post('/broadcasting/auth', channelAsk('status'))->assertForbidden();
    $this->post('/broadcasting/auth', channelAsk('status'))->assertForbidden();
});

it('allows subscribing with status.view', function () {
    $response = $this->actingAs(userWith('status.view'))->post('/broadcasting/auth', channelAsk('status'))->assertOk();

    // The signature is the one of the app key; the secret never travels.
    expect($response->json('auth'))->toStartWith('tesserarr-test-key:')
        ->and($response->getContent())->not->toContain('tesserarr-test-secret');
});

it('denies subscribing to private-satellites without satellites.manage', function () {
    // status.view alone is no right to the satellites.
    $this->actingAs(userWith('status.view'))->post('/broadcasting/auth', channelAsk('satellites'))->assertForbidden();
    $this->actingAs(User::factory()->withRole(Roles::USER)->create())->post('/broadcasting/auth', channelAsk('satellites'))->assertForbidden();
});

it('allows subscribing to private-satellites with satellites.manage', function () {
    $this->actingAs(userWith('satellites.manage'))->post('/broadcasting/auth', channelAsk('satellites'))->assertOk();
});

it('lets the operator into both channels', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post('/broadcasting/auth', channelAsk('status'))->assertOk();
    $this->actingAs($operator)->post('/broadcasting/auth', channelAsk('satellites'))->assertOk();
});

it('refuses a locked account that holds the permission', function () {
    $user = userWith('status.view');
    $user->forceFill(['locked_at' => now()])->save();

    // The locked account is sent away before the channel is asked (302), or refused by it (403): never a signature.
    $response = $this->actingAs($user)->post('/broadcasting/auth', channelAsk('status'));

    expect($response->status())->toBeIn([302, 403])->and($response->getContent())->not->toContain('tesserarr-test-key');
});

it('refuses a channel that does not exist', function () {
    $this->actingAs(User::factory()->operator()->create())->post('/broadcasting/auth', channelAsk('invented'))->assertForbidden();
});

it('refuses a satellite token on /broadcasting/auth', function () {
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'last_seen_at' => now()]);
    $plain = $satellite->createToken('satellite', ['satellite.execute'])->plainTextToken;

    // The route belongs to the session: a bearer token is not read, so there is no one to authorise.
    $this->withToken($plain)->postJson('/broadcasting/auth', channelAsk('status'))->assertForbidden();
    $this->withToken($plain)->postJson('/broadcasting/auth', channelAsk('satellites'))->assertForbidden();
});

it('refuses an account token on /broadcasting/auth as well', function () {
    $operator = User::factory()->operator()->create();
    $plain = $operator->createToken('api', ['status.view'])->plainTextToken;

    $this->withToken($plain)->postJson('/broadcasting/auth', channelAsk('status'))->assertForbidden();
});

it('lets only the host of the application URL open a socket, unless the operator names others', function (array $env, array $expected) {
    $repository = Env::getRepository();
    $before = ['APP_URL' => $repository->get('APP_URL'), 'REVERB_ALLOWED_ORIGINS' => $repository->get('REVERB_ALLOWED_ORIGINS')];
    foreach (['APP_URL', 'REVERB_ALLOWED_ORIGINS'] as $name) {
        $repository->clear($name);
    }
    foreach ($env as $name => $value) {
        $repository->set($name, $value);
    }

    try {
        $apps = (require config_path('reverb.php'))['apps']['apps'];
    } finally {
        foreach ($before as $name => $value) {
            $repository->clear($name);
            if ($value !== null) {
                $repository->set($name, $value);
            }
        }
    }

    expect($apps[0]['allowed_origins'])->toBe($expected);
})->with([
    'the application URL' => [['APP_URL' => 'https://tesserarr.example.org'], ['tesserarr.example.org']],
    'with a port' => [['APP_URL' => 'http://localhost:8080'], ['localhost']],
    'named by the operator' => [['APP_URL' => 'https://a.example.org', 'REVERB_ALLOWED_ORIGINS' => 'a.example.org, b.example.org'], ['a.example.org', 'b.example.org']],
    'no application URL' => [[], ['*']],
]);
