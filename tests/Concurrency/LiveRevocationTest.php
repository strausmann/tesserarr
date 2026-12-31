<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\AccountRemoval;
use App\Authorization\Roles;
use App\Http\Middleware\RequireConfirmation;
use App\Mfa\SecurityAction;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Spatie\Permission\Models\Role;
use Tests\Support\ReverbClient;

/*
| A real Reverb, and a client that holds its channel signature back: the
| signature has no expiry, and closing the connections of an account reaches
| only what is already subscribed. What the account may no longer have is
| refused at the moment of subscribing (ADR-0025).
*/

// The fresh confirmation of these changes has its own tests (ContainmentTest).
beforeEach(fn () => $this->withoutMiddleware(RequireConfirmation::class));

beforeEach(function () {
    (new RolesSeeder)->run();

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    config([
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => $this->port,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);
    Broadcast::purge('reverb');
    require base_path('routes/channels.php');

    // The check of the open sockets stays at its 30 seconds, so these tests see the closing call alone.
    startReverb();
});

/** @param array<string, string> $env */
function startReverb(array $env = []): void
{
    $test = test();
    $test->reverb = Process::path(base_path())->forever()
        ->env(['APP_ENV' => 'testing', 'REVERB_ALLOWED_ORIGINS' => 'localhost', ...$env])
        ->start([PHP_BINARY, 'artisan', 'reverb:start', '--host=127.0.0.1', "--port={$test->port}"]);
    $deadline = microtime(true) + 20;
    while (@file_get_contents("http://127.0.0.1:{$test->port}/up") === false) {
        expect($test->reverb->running())->toBeTrue($test->reverb->output().$test->reverb->errorOutput())
            ->and(microtime(true))->toBeLessThan($deadline, 'Reverb did not come up');
        usleep(50_000);
    }
}

afterEach(function () {
    /** @var InvokedProcess $reverb */
    $reverb = $this->reverb;
    $reverb->signal(SIGKILL);
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    Role::query()->whereNotIn('name', [Roles::OPERATOR, Roles::USER])->delete();
    (new RolesSeeder)->run();
});

/** An account with status.view, and a client that already holds the signature for private-status. */
function heldSignature(int $port): array
{
    Role::create(['name' => 'watcher', 'guard_name' => Roles::GUARD])->givePermissionTo('status.view');
    $watcher = User::factory()->withRole('watcher')->create(['username' => 'watcher']);
    $client = new ReverbClient($port, (string) config('broadcasting.connections.reverb.key'));
    $signed = test()->actingAs($watcher)
        ->post('/broadcasting/auth', ['socket_id' => $client->socketId, 'channel_name' => 'private-status'])
        ->assertOk()->json();

    return [$watcher, $client, ['channel' => 'private-status', 'auth' => $signed['auth'], 'channel_data' => $signed['channel_data']]];
}

/** What the server answers a subscription, and whether an event sent to the channel then arrives. */
function subscribeAndListen(ReverbClient $client, array $subscription): array
{
    $client->send('pusher:subscribe', $subscription);
    $answer = $client->read()['event'] ?? null;
    Broadcast::connection('reverb')->broadcast(['private-status'], 'probe', ['n' => 1]);

    return [$answer, ($client->read(1.0)['event'] ?? null) === 'probe'];
}

it('lets an account that keeps its permission subscribe and listen', function () {
    [, $client, $subscription] = heldSignature($this->port);

    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);
});

it('refuses a signature made before the account lost the channel', function (Closure $revoke) {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    [$watcher, $client, $subscription] = heldSignature($this->port);

    $revoke($watcher, $operator);

    expect(subscribeAndListen($client, $subscription))->toBe(['pusher:subscription_error', false]);
})->with([
    'removed' => [fn (User $watcher, User $operator) => app(AccountRemoval::class)->remove($watcher, $operator)],
    'locked' => [fn (User $watcher) => $watcher->forceFill(['locked_at' => now()])->save()],
    'another role' => [fn (User $watcher) => $watcher->syncRoles([Roles::USER])],
    'the permission taken from the role' => [fn () => Role::findByName('watcher', Roles::GUARD)->syncPermissions([])],
]);

it('ends an open subscription when the account loses the channel', function (Closure $revoke) {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    [$watcher, $client, $subscription] = heldSignature($this->port);
    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);

    $revoke($watcher, $operator);
    Broadcast::connection('reverb')->broadcast(['private-status'], 'probe', ['n' => 2]);

    expect($client->read(1.0)['event'] ?? null)->not->toBe('probe');
})->with([
    'removed' => [fn (User $watcher, User $operator) => app(AccountRemoval::class)->remove($watcher, $operator)],
    'locked on the console' => [fn () => expect(Artisan::call('tesserarr:user:lock', ['username' => 'watcher']))->toBe(0)],
    'another role on the console' => [fn () => expect(Artisan::call('tesserarr:role:assign', ['username' => 'watcher', 'role' => Roles::USER]))->toBe(0)],
    'the permission taken from the role' => [fn (User $watcher, User $operator) => test()->actingAs($operator)->put('/roles/'.Role::findByName('watcher', Roles::GUARD)->id, ['permissions' => []])->assertRedirect()],
    'the role deleted' => [fn (User $watcher, User $operator) => test()->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ChangeRole))->delete('/roles/'.Role::findByName('watcher', Roles::GUARD)->id)->assertRedirect()],
]);

/** The signature the application would give this socket for the channel with these data. */
function signedByApp(ReverbClient $client, string $channel, ?string $data = null): string
{
    $text = $client->socketId.':'.$channel.($data === null ? '' : ':'.$data);

    return config('broadcasting.connections.reverb.key').':'.hash_hmac('sha256', $text, (string) config('broadcasting.connections.reverb.secret'));
}

/** Whether the server still holds the socket: it answers a ping. */
function stillConnected(ReverbClient $client): bool
{
    $client->send('pusher:ping', []);

    return ($client->read(1.0)['event'] ?? null) === 'pusher:pong';
}

it('subscribes nothing but the private channels of the application', function (string $channel) {
    $client = new ReverbClient($this->port, (string) config('broadcasting.connections.reverb.key'));
    $data = (string) json_encode(['user_id' => '999999']);

    $client->send('pusher:subscribe', ['channel' => $channel, 'auth' => signedByApp($client, $channel, $data), 'channel_data' => $data]);

    expect($client->read()['event'] ?? null)->toBe('pusher:subscription_error');
})->with(['anything', 'status', 'cache-status', 'presence-status', 'private-encrypted-status', 'private-cache-status', 'private-status-2']);

it('closes a socket that first named another account in an unsigned channel', function () {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    [$watcher, $client, $subscription] = heldSignature($this->port);
    $client->send('pusher:subscribe', ['channel' => 'anything', 'channel_data' => (string) json_encode(['user_id' => (string) $operator->id])]);
    expect($client->read()['event'] ?? null)->toBe('pusher:subscription_error');
    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);

    app(AccountRemoval::class)->remove($watcher, $operator);

    expect(stillConnected($client))->toBeFalse();
});

it('keeps a socket with the account of its first subscription', function () {
    [$watcher, $client, $subscription] = heldSignature($this->port);
    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);
    $other = User::factory()->operator()->create(['username' => 'op-one']);
    $data = (string) json_encode(['user_id' => (string) $other->id, 'epoch' => (int) $other->sign_in_epoch]);

    // A signature the application really gave the other account for this very socket.
    $client->send('pusher:subscribe', ['channel' => 'private-satellites', 'auth' => signedByApp($client, 'private-satellites', $data), 'channel_data' => $data]);

    expect($client->read()['event'] ?? null)->toBe('pusher:subscription_error');
    app(AccountRemoval::class)->remove($watcher, $other);
    expect(stillConnected($client))->toBeFalse();
});

it('passes no message of a client on, subscribed or not', function () {
    [, $member, $subscription] = heldSignature($this->port);
    expect(subscribeAndListen($member, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);
    $stranger = new ReverbClient($this->port, (string) config('broadcasting.connections.reverb.key'));

    foreach ([$member, $stranger] as $sender) {
        $sender->send('client-forged', ['state' => 'online'], 'private-status');

        expect($sender->read()['event'] ?? null)->toBe('pusher:error');
    }
});

it('refuses a private channel without the account it was signed for', function () {
    $client = new ReverbClient($this->port, (string) config('broadcasting.connections.reverb.key'));
    // Signed with the app secret, as before the account was named: still not enough.
    $auth = config('broadcasting.connections.reverb.key').':'.hash_hmac('sha256', $client->socketId.':private-status', (string) config('broadcasting.connections.reverb.secret'));

    expect(subscribeAndListen($client, ['channel' => 'private-status', 'auth' => $auth]))->toBe(['pusher:subscription_error', false]);
});

/** Restarts the server with a check of its sockets every second, and subscribes a watcher. */
function watcherWithSweep(): array
{
    test()->reverb->signal(SIGKILL);
    test()->reverb->wait();
    startReverb(['TESSERARR_TEST_LIVE_SWEEP' => '1']);
    [$watcher, $client, $subscription] = heldSignature(test()->port);
    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);

    return [$watcher, $client];
}

/** Whether the server closes the socket within a few checks. */
function closedByTheServer(ReverbClient $client): bool
{
    $deadline = microtime(true) + 5;
    while (stillConnected($client)) {
        if (microtime(true) > $deadline) {
            return false;
        }
        usleep(200_000);
    }

    return true;
}

it('closes the socket at its next check when the closing call did not arrive', function () {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    [$watcher, $client] = watcherWithSweep();
    // Nothing listens there: the call of the removal fails.
    config(['broadcasting.connections.reverb.options.port' => 1]);
    Broadcast::purge('reverb');
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings) {
        $warnings[] = $entry->context;
    });

    app(AccountRemoval::class)->remove($watcher, $operator);

    expect(array_column($warnings, 'account'))->toBe([$watcher->id]);
    expect(closedByTheServer($client))->toBeTrue();
});

it('closes the socket at its next check when nothing called at all', function (Closure $revoke) {
    [$watcher, $client] = watcherWithSweep();

    $revoke($watcher);

    expect(closedByTheServer($client))->toBeTrue();
})->with([
    'the account is gone' => [fn (User $watcher) => DB::table('users')->where('id', $watcher->id)->delete()],
    'locked' => [fn (User $watcher) => $watcher->forceFill(['locked_at' => now()])->save()],
    'another role' => [fn (User $watcher) => $watcher->syncRoles([Roles::USER])],
    'the permission taken from the role' => [fn () => Role::findByName('watcher', Roles::GUARD)->syncPermissions([])],
    'its sessions were ended' => [fn (User $watcher) => $watcher->forceFill(['sign_in_epoch' => 1])->save()],
]);

it('leaves the socket of an account that may still listen open over the checks', function () {
    [, $client] = watcherWithSweep();

    usleep(2_500_000);

    expect(stillConnected($client))->toBeTrue();
});

/*
| A database that is gone or hangs, seen by the server alone: it reaches it
| through a relay (tests/Support/tcp-relay.php). The cache is in the database,
| as the image ships it: the server reads its restart signal from there.
*/

function startRelay(int $port): InvokedProcess
{
    $database = config('database.connections.'.config('database.default'));
    $relay = Process::forever()->start([PHP_BINARY, base_path('tests/Support/tcp-relay.php'), (string) $port, (string) $database['host'], (string) $database['port']]);
    $deadline = microtime(true) + 5;
    while (@fsockopen('127.0.0.1', $port) === false) {
        expect(microtime(true))->toBeLessThan($deadline, 'The relay did not come up');
        usleep(20_000);
    }

    return $relay;
}

/** @return array{User, ReverbClient, InvokedProcess, int} the watcher, its open socket, the relay and its port */
function watcherBehindRelay(int $unchecked): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $relay = startRelay($port);
    test()->reverb->signal(SIGKILL);
    test()->reverb->wait();
    startReverb([
        'CACHE_STORE' => 'database', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port,
        'TESSERARR_TEST_LIVE_SWEEP' => '1', 'TESSERARR_TEST_LIVE_UNCHECKED' => (string) $unchecked,
    ]);
    [$watcher, $client, $subscription] = heldSignature(test()->port);
    expect(subscribeAndListen($client, $subscription))->toBe(['pusher_internal:subscription_succeeded', true]);

    return [$watcher, $client, $relay, $port];
}

/**
 * Pings for $seconds and answers the longest a ping waited, or null when the server closed the socket first.
 * $closedAfter receives how long after the start that was.
 */
function longestPing(ReverbClient $client, float $seconds, ?float &$closedAfter = null): ?float
{
    $start = microtime(true);
    $longest = 0.0;
    while (microtime(true) - $start < $seconds) {
        $sent = microtime(true);
        $client->send('pusher:ping', []);
        $answered = ($client->read(10.0)['event'] ?? null) === 'pusher:pong';
        $longest = max($longest, microtime(true) - $sent);
        if (! $answered) {
            $closedAfter = microtime(true) - $start;

            return null;
        }
        usleep(100_000);
    }

    return $longest;
}

/** Whether a new client gets the channel: the server reads the database again. */
function subscribesAnew(User $watcher): bool
{
    $client = new ReverbClient(test()->port, (string) config('broadcasting.connections.reverb.key'));
    $signed = test()->actingAs($watcher)->post('/broadcasting/auth', ['socket_id' => $client->socketId, 'channel_name' => 'private-status'])->assertOk()->json();

    return subscribeAndListen($client, ['channel' => 'private-status', 'auth' => $signed['auth'], 'channel_data' => $signed['channel_data']])
        === ['pusher_internal:subscription_succeeded', true];
}

it('stays up when the database goes away, and asks it again once it is back', function () {
    [$watcher, $client, $relay, $port] = watcherBehindRelay(unchecked: 60);

    $relay->signal(SIGKILL);
    $relay->wait();
    // Longer than the five seconds after which Reverb reads its restart signal from the cache.
    $longest = longestPing($client, 8);
    $running = $this->reverb->running();
    $relay = startRelay($port);
    $again = subscribesAnew($watcher);
    $relay->signal(SIGKILL);

    expect([$running, $longest !== null, $again])->toBe([true, true, true]);
});

it('answers while the database hangs, and closes the sockets once it stayed silent too long', function () {
    [$watcher, $client, $relay] = watcherBehindRelay(unchecked: 8);

    $relay->signal(SIGSTOP);
    // 7 seconds: past the restart poll, short of the 8 after which the sockets are closed.
    $early = longestPing($client, 6);
    $longest = longestPing($client, 20, $closedAfter);
    $running = $this->reverb->running();
    $relay->signal(SIGCONT);
    // Longer than the server waits after a read that hung.
    sleep(11);
    $again = subscribesAnew($watcher);
    $relay->signal(SIGKILL);

    expect($early)->not->toBeNull()->toBeLessThan(5.0)
        ->and($longest)->toBeNull()
        ->and($closedAfter)->toBeLessThan(15.0)
        ->and([$running, $again])->toBe([true, true]);
});

it('answers while a table is locked, and closes the sockets once it stayed locked too long', function () {
    [, $client, $relay] = watcherBehindRelay(unchecked: 8);

    DB::beginTransaction();
    DB::statement('lock table users in access exclusive mode');
    try {
        $early = longestPing($client, 5);
        $longest = longestPing($client, 20, $closedAfter);
    } finally {
        DB::rollBack();
        $relay->signal(SIGKILL);
    }

    expect($early)->not->toBeNull()->toBeLessThan(5.0)
        ->and($longest)->toBeNull()
        ->and($closedAfter)->toBeLessThan(15.0);
});
