<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Broadcasting\AllowedOrigins;
use App\Broadcasting\OriginCheckingServer;
use App\Models\User;
use App\Satellites\Satellite;
use Laravel\Reverb\Application;
use Laravel\Reverb\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Laravel\Reverb\Protocols\Pusher\Server;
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

it('lets only the address of the application URL open a socket, unless the operator names others', function (?string $named, ?string $appUrl, array $expected) {
    expect(AllowedOrigins::from($named, $appUrl))->toBe($expected);
})->with([
    'the application URL' => [null, 'https://tesserarr.example.org', ['https://tesserarr.example.org']],
    'with a path and the default port' => [null, 'https://Tesserarr.example.org:443/app', ['https://tesserarr.example.org']],
    'with a port' => [null, 'http://localhost:8080', ['http://localhost:8080']],
    'named by the operator' => ['a.example.org, b.example.org', 'https://a.example.org', ['a.example.org', 'b.example.org']],
    'no application URL' => [null, null, ['*']],
    'an application URL without a scheme' => [null, 'tesserarr.example.org', ['*']],
]);

it('compares the scheme, the host and the port of an origin with an allowed address', function (array $allowed, ?string $origin, bool $expected) {
    expect(AllowedOrigins::allows($allowed, $origin))->toBe($expected);
})->with([
    'the same address' => [['https://tesserarr.example.org'], 'https://tesserarr.example.org', true],
    'the default port written out' => [['https://tesserarr.example.org'], 'https://tesserarr.example.org:443', true],
    'upper case' => [['https://tesserarr.example.org'], 'HTTPS://Tesserarr.Example.org', true],
    'the plain http page of the same host' => [['https://tesserarr.example.org'], 'http://tesserarr.example.org', false],
    'another port of the same host' => [['https://tesserarr.example.org'], 'https://tesserarr.example.org:8443', false],
    'another host' => [['https://tesserarr.example.org'], 'https://elsewhere.example.net', false],
    'no origin' => [['https://tesserarr.example.org'], null, false],
    'an opaque origin' => [['https://tesserarr.example.org'], 'null', false],
    'a host name of the operator, any scheme and port' => [['a.example.org'], 'http://a.example.org:8080', true],
    'a host pattern of the operator' => [['*.example.org'], 'https://b.example.org', true],
    'an address of the operator' => [['https://a.example.org:8443'], 'https://a.example.org', false],
    'anything' => [['*'], 'https://elsewhere.example.net', true],
]);

it('runs the socket server of Reverb with this comparison', function (string $origin, bool $allowed) {
    app()->instance(ChannelManager::class, Mockery::mock(ChannelManager::class));
    $server = app(Server::class);
    $application = Mockery::mock(Application::class);
    $application->shouldReceive('allowedOrigins')->andReturn(['https://tesserarr.example.org']);
    $connection = new Connection(Mockery::mock(WebSocketConnection::class), $application, $origin);
    $verify = fn () => (new ReflectionMethod($server, 'verifyOrigin'))->invoke($server, $connection);

    expect($server)->toBeInstanceOf(OriginCheckingServer::class);
    $allowed ? expect($verify())->toBeNull() : expect($verify)->toThrow(InvalidOrigin::class);
})->with([
    'the page of the application' => ['https://tesserarr.example.org', true],
    'the same host over http' => ['http://tesserarr.example.org', false],
]);

it('answers a guest who asks for a channel without the private prefix with 403, not with an error', function (string $channel) {
    config(['app.debug' => false]); // as in production: a debug instance names the trace of every error
    $response = $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('TypeError')->not->toContain('trace');
})->with(['status', 'satellites', 'App.Models.User.1']);

it('limits how often the channel authorisation is asked', function () {
    foreach (range(1, 120) as $i) {
        $this->post('/broadcasting/auth', channelAsk('status'))->assertForbidden();
    }

    $this->post('/broadcasting/auth', channelAsk('status'))->assertTooManyRequests();
});
