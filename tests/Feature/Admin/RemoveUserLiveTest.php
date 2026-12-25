<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Pusher\Pusher;

/*
| An open WebSocket of an account is closed when it is removed, locked or
| given another role (ADR-0025). The connection is named by the account id in
| the channel_data of its authorisation.
*/

/** Replaces the broadcaster by one whose Pusher client is $pusher. */
function broadcastThrough(Pusher $pusher): void
{
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->andReturn(new PusherBroadcaster($pusher));
    app()->instance(Factory::class, $factory);
}

it('signs a channel authorisation with the id of the account', function () {
    $user = User::factory()->operator()->create();

    $response = $this->actingAs($user)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-status'])->assertOk();

    $data = (string) $response->json('channel_data');
    expect(json_decode($data, true))->toBe(['user_id' => (string) $user->id])
        ->and($response->json('auth'))->toBe('tesserarr-test-key:'.hash_hmac('sha256', '1234.5678:private-status:'.$data, 'tesserarr-test-secret'));
});

it('closes the connections of an account that is removed', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->once()->with((string) $anna->id);
    broadcastThrough($pusher);

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::RemoveAccount))
        ->deleteJson("/users/{$anna->id}")->assertOk();
});

it('removes the account also when the WebSocket server does not answer', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->once()->andThrow(new RuntimeException('connection refused'));
    broadcastThrough($pusher);

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::RemoveAccount))
        ->deleteJson("/users/{$anna->id}")->assertOk();

    expect(User::query()->find($anna->id))->toBeNull();
});

it('closes the connections of an account that is locked or gets another role', function (string $method, string $url, array $body) {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->once()->with((string) $anna->id);
    broadcastThrough($pusher);

    $this->actingAs($operator)->json($method, str_replace('{id}', (string) $anna->id, $url), $body)->assertRedirect();
})->with([
    'locked' => ['POST', '/users/{id}/lock', []],
    'another role' => ['PUT', '/users/{id}/role', ['role' => Roles::OPERATOR]],
]);

it('closes nothing when the change is refused', function () {
    $operator = User::factory()->operator()->create();
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldNotReceive('terminateUserConnections');
    broadcastThrough($pusher);

    $this->actingAs($operator)->putJson("/users/{$operator->id}/role", ['role' => Roles::USER])->assertStatus(409);
});
