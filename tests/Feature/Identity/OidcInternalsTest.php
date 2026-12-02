<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\DnsHostResolver;
use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\HostResolver;
use App\Identity\Oidc\OidcEndpointPolicy;
use App\Identity\Oidc\OidcFlow;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcSignIn;
use App\Identity\Oidc\OidcSignInFailed;
use App\Identity\Oidc\OidcTransportFailed;
use App\Models\User;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Mail;

/*
| The parts of the OIDC sign-in (task 13) that the end-to-end tests of
| OidcLoginTest reach only in a failure: the resolver, the guarded client
| on a connection that fails, malformed tokens and flows, and the second
| first sign-in that finds the identity made by the first.
*/

it('resolves an address literal to itself and an unknown name to nothing', function () {
    $resolver = new DnsHostResolver;

    expect($resolver->resolve('192.0.2.7'))->toBe(['192.0.2.7'])
        ->and($resolver->resolve('[2001:db8::1]'))->toBe(['2001:db8::1'])
        ->and($resolver->resolve('nothing.invalid'))->toBe([]);
});

it('reports a provider it cannot reach without naming its address', function () {
    // A listed private host on a closed local port: the guard lets it through, the connection fails.
    config(['tesserarr.oidc.private_hosts' => ['idp.home.example'], 'tesserarr.oidc.connect_timeout' => 1, 'tesserarr.oidc.timeout' => 2]);
    $resolver = new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return ['127.0.0.1'];
        }
    };
    $client = new GuardedOidcClient(new OidcEndpointPolicy($resolver));
    $request = new Request('GET', 'https://idp.home.example:'.Tests\Support\closedPort().'/.well-known/openid-configuration');

    try {
        $client->sendRequest($request);
        $this->fail('no exception');
    } catch (OidcTransportFailed $failed) {
        expect($failed->getMessage())->toBe('The OIDC provider could not be reached.')
            ->and($failed->getMessage())->not->toContain('idp.home.example')
            ->and($failed->getRequest())->toBe($request);
    }
});

it('refuses a token answer without an id token and a discovery document that is no json', function () {
    $provider = oidcProvider();
    oidcAccount2($provider, 'subject-1');
    $started = oidcStart($provider);
    // No ID token at all: the provider answered the code with an error.
    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $broken = oidcProvider('broken');
    // A discovery document without an issuer.
    fakeIdp()->addIssuer($broken->issuer, discovery: ['issuer' => null]);
    $this->post(route('oidc.start', ['provider' => $broken->slug]))->assertSessionHasErrors('oidc');
});

it('refuses an id token without a usable subject', function (mixed $sub) {
    $provider = oidcProvider();

    expect(fn () => app(OidcSignIn::class)->claimOf($provider, ['sub' => $sub]))
        ->toThrow(OidcSignInFailed::class, 'token');
})->with([null, '', 42, str_repeat('s', 256)]);

it('finds no flow in a malformed session entry', function () {
    $provider = oidcProvider();
    session()->put('oidc.flows.'.$provider->id, ['state' => 'x']);

    expect(OidcFlow::pull(session()->driver(), $provider, 'x'))->toBeNull();
});

it('signs the second first sign-in in as the account the first one bound', function () {
    Mail::fake();
    $user = User::factory()->withRole(Roles::USER)->withConfirmedEmail('sam@example.org')->create();
    withConfirmedTotp($user);
    $provider = oidcProvider(attributes: ['auto_link_by_verified_email' => true]);
    // The other side of the race binds the identity while this one waits at the barrier.
    app()->instance(ConcurrencyBarrier::class, new class($user, $provider) implements ConcurrencyBarrier
    {
        public function __construct(private User $user, private OidcProvider $provider) {}

        public function reached(string $point): void
        {
            app(IdentityLinker::class)->attach($this->user, new IdentityClaim(LoginMethod::Oidc, $this->provider->key(), 'same'), AttachReason::AutoLinked);
        }
    });
    $flow = new OidcFlow($provider->id, 's', 'n', 'v', OidcFlow::SIGN_IN, null, time());

    $result = app(OidcSignIn::class)->complete($provider, ['sub' => 'same', 'email' => 'sam@example.org', 'email_verified' => true, 'auth_time' => time()], $flow, '192.0.2.1');

    expect($result->user->id)->toBe($user->id)
        ->and($result->autoLinked)->toBeFalse()
        // The identity was bound by auto-link: this sign-in also needs the own factor.
        ->and($result->pendingIdentityId)->toBe(Identity::query()->sole()->id);
    Mail::assertNothingQueued();
});

function oidcAccount2(OidcProvider $provider, string $sub): User
{
    $user = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $sub), AttachReason::Invited);

    return $user;
}
