<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\Oidc\OidcFlow;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderLogos;
use App\Invitations\InvitationService;
use App\Mfa\MfaEvidence;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Jose\Component\KeyManagement\JWKFactory;
use Tests\Support\Oidc\FakeIdp;

/*
| OIDC sign-in (task 13, Spec 9.2, 9.3, 16.14): several providers in
| parallel, the identity is (provider id, sub), state, nonce and PKCE bound
| per provider in the session, trust in the provider's second factor per
| provider. Against FakeIdp: synthetic keys and tokens.
*/

/** An account with an OIDC identity at $provider for $sub. */
function oidcAccount(OidcProvider $provider, string $sub, ?User $user = null): User
{
    $user ??= User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $sub), AttachReason::Invited);

    return $user;
}

it('signs in the account of an existing identity', function () {
    $provider = oidcProvider();
    $user = oidcAccount($provider, 'subject-1');

    oidcSignIn($provider, ['sub' => 'subject-1'])->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    $context = SessionAuthContext::of(session()->driver(), $user);
    expect($context?->method)->toBe(LoginMethod::Oidc)
        ->and($context?->providerKey)->toBe('oidc:'.$provider->id);
});

it('sends state, nonce, the S256 challenge and max_age to the provider and the verifier to the token endpoint', function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    $provider = oidcProvider(attributes: ['max_age' => 600]);
    oidcAccount($provider, 'subject-1');

    // The redirect URI comes from APP_URL, never from the Host header of the request.
    $started = oidcStart($provider);
    expect($started['query'])->toMatchArray([
        'response_type' => 'code',
        'client_id' => OIDC_CLIENT_ID,
        'code_challenge_method' => 'S256',
        'max_age' => '600',
        'scope' => 'openid email profile',
        'redirect_uri' => 'https://tesserarr.example.org/auth/oidc/home/callback',
    ]);
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']]);
    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))->assertRedirect(route('home'));

    parse_str((string) fakeIdp()->lastRequestTo('/token')?->getBody(), $form);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) $form['code_verifier'], true)), '+/', '-_'), '=');
    expect($challenge)->toBe($started['query']['code_challenge'])
        ->and($form['grant_type'])->toBe('authorization_code');
});

it('creates two different identities for the same sub at two providers', function () {
    // Both providers may bind the confirmed address: the same sub signs in at both.
    $user = User::factory()->withRole(Roles::USER)->withConfirmedEmail('sam@example.org')->create();
    withConfirmedTotp($user);
    $a = oidcProvider('alpha', ['auto_link_by_verified_email' => true]);
    $b = oidcProvider('beta', ['auto_link_by_verified_email' => true]);
    $claims = ['sub' => 'same-subject', 'email' => 'sam@example.org', 'email_verified' => true];

    oidcSignIn($a, $claims)->assertRedirect(route('home'));
    auth()->logout();
    oidcSignIn($b, $claims)->assertRedirect(route('home'));

    expect(Identity::query()->where('subject', 'same-subject')->orderBy('id')->pluck('provider_key')->all())
        ->toBe(['oidc:'.$a->id, 'oidc:'.$b->id]);
});

it('rejects a callback for provider B carrying the state of provider A', function () {
    $a = oidcProvider('alpha');
    $b = oidcProvider('beta');
    oidcAccount($b, 'subject-1');
    $started = oidcStart($a);
    fakeIdp()->willIssue($b->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']]);

    $this->get(route('oidc.callback', ['provider' => 'beta', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $this->assertGuest();
    // Refused before the token endpoint was asked.
    expect(fakeIdp()->lastRequestTo('/token'))->toBeNull();
});

it('refuses a callback whose state was used already or never started', function () {
    $provider = oidcProvider();
    oidcAccount($provider, 'subject-1');
    $started = oidcStart($provider);
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']]);
    $callback = route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]);

    $this->get($callback)->assertRedirect(route('home'));
    auth()->logout();
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']]);
    $this->get($callback)->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
});

it('shows one button per enabled provider in sort order and none for a disabled one', function () {
    oidcProvider('zeta', ['display_name' => 'Zeta', 'sort_order' => 1]);
    $firm = oidcProvider('alpha', ['display_name' => 'Firm', 'sort_order' => 2]);
    app(OidcProviderLogos::class)->put($firm, oidcLogoBytes(), 'image/png');
    oidcProvider('home', ['display_name' => 'Home', 'sort_order' => 0]);
    oidcProvider('off', ['display_name' => 'Off', 'enabled' => false]);

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('oidc', [
            ['slug' => 'home', 'name' => 'Home', 'logo' => null],
            ['slug' => 'zeta', 'name' => 'Zeta', 'logo' => null],
            // The logo comes from Tesserarr itself (operator ruling 08.12.2026).
            ['slug' => 'alpha', 'name' => 'Firm', 'logo' => '/auth/oidc/logos/'.hash('sha256', oidcLogoBytes())],
        ]));
});

it('rejects callbacks for a disabled provider but keeps its identities', function () {
    $provider = oidcProvider();
    $user = oidcAccount($provider, 'subject-1');
    $started = oidcStart($provider);
    $provider->update(['enabled' => false]);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))->assertNotFound();
    $this->post(route('oidc.start', ['provider' => 'home']))->assertNotFound();

    $this->assertGuest();
    expect($user->identities()->where('provider_key', $provider->key())->count())->toBe(1);
});

it('applies the mfa trust of the provider that signed in, not of another', function () {
    $trusting = oidcProvider('trusting', ['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);
    $strict = oidcProvider('strict', ['mfa_trust' => UpstreamMfaTrust::RequireOwnFactor]);
    // Trust never covers administrators; a plain account under "a second factor for everybody" shows it.
    app(Settings::class)->set('mfa.required', true, Actor::cli('test'));
    $operator = User::factory()->create();
    withConfirmedTotp($operator);
    oidcAccount($trusting, 'op', $operator);
    oidcAccount($strict, 'op', $operator);

    oidcSignIn($strict, ['sub' => 'op'])->assertRedirect(route('home'));
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));
    auth()->logout();

    oidcSignIn($trusting, ['sub' => 'op'])->assertRedirect();
    $this->get(route('account'))->assertOk();
});

it('asks for an own factor when trust is trust_if_proven and amr is missing', function () {
    $provider = oidcProvider(attributes: ['mfa_trust' => UpstreamMfaTrust::TrustIfProven]);
    // Trust never covers administrators; a plain account under "a second factor for everybody" shows it.
    app(Settings::class)->set('mfa.required', true, Actor::cli('test'));
    $operator = User::factory()->create();
    withConfirmedTotp($operator);
    oidcAccount($provider, 'op', $operator);

    oidcSignIn($provider, ['sub' => 'op'])->assertRedirect(route('home'));
    $this->get(route('account'))->assertRedirect(route('mfa.challenge'));
    expect(SessionAuthContext::of(session()->driver(), $operator)?->upstreamEvidence)->toBe(MfaEvidence::NotProven);

    // The same provider with amr naming a second factor: trusted.
    auth()->logout();
    oidcSignIn($provider, ['sub' => 'op', 'amr' => ['pwd', 'otp']])->assertRedirect();
    $this->get(route('account'))->assertOk();
});

it('never offers trust_if_proven for plex or header', function () {
    expect(UpstreamMfaTrust::availableFor(LoginMethod::Plex))->not->toContain(UpstreamMfaTrust::TrustIfProven)
        ->and(UpstreamMfaTrust::availableFor(LoginMethod::Header))->not->toContain(UpstreamMfaTrust::TrustIfProven)
        ->and(UpstreamMfaTrust::availableFor(LoginMethod::Oidc))->toContain(UpstreamMfaTrust::TrustIfProven);

    // A stored "trust if proven" for Plex or the header counts as the default.
    app(Settings::class)->set('login.plex.mfa_trust', 'trust_if_proven', Actor::cli('test'));
    app(Settings::class)->set('login.header.mfa_trust', 'trust_if_proven', Actor::cli('test'));
    expect(app(LoginMethodSettings::class)->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::RequireOwnFactor)
        ->and(app(LoginMethodSettings::class)->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::RequireOwnFactor);

    // And the provider form takes it for OIDC only.
    $operator = User::factory()->operator()->create();
    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::OidcProvider))
        ->post(route('settings.oidc.store'), oidcForm(['mfa_trust' => 'trust_if_proven']))->assertSessionHasNoErrors();
});

it('keeps identities when a provider slug is renamed', function () {
    $provider = oidcProvider('old-name');
    $user = oidcAccount($provider, 'subject-1');
    $provider->update(['slug' => 'new-name']);

    oidcSignIn($provider->fresh(), ['sub' => 'subject-1'])->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    expect(Identity::query()->count())->toBe(1);
});

it('keeps oidc state and nonce only in the session', function () {
    $provider = oidcProvider();
    $response = $this->post(route('oidc.start', ['provider' => 'home']));
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    $flow = session('oidc.flows.'.$provider->id);
    expect($flow['state'])->toBe($query['state'])
        ->and($flow['nonce'])->toBe($query['nonce'])
        // The verifier never leaves the server; only its S256 hash is sent.
        ->and($query)->not->toHaveKey('code_verifier')
        ->and(json_encode($query))->not->toContain($flow['verifier']);
    foreach ($response->headers->getCookies() as $cookie) {
        expect((string) $cookie->getValue())->not->toContain($query['state'])->not->toContain($query['nonce']);
    }
    foreach (['sessions', 'cache', 'audit_log', 'app_settings', 'oidc_providers'] as $table) {
        if (Schema::hasTable($table)) {
            $dump = json_encode(DB::table($table)->get());
            expect($dump)->not->toContain($query['state'])->not->toContain($query['nonce']);
        }
    }
});

it('throttles /auth/oidc/{provider}/start to 20 per minute per address', function () {
    oidcProvider();

    for ($i = 1; $i <= 20; $i++) {
        $this->post(route('oidc.start', ['provider' => 'home']))->assertRedirect();
    }
    $this->post(route('oidc.start', ['provider' => 'home']))->assertStatus(429);
    // Another address has its own budget.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->post(route('oidc.start', ['provider' => 'home']))->assertRedirect();
});

it('rejects a wrong nonce', function () {
    $provider = oidcProvider();
    oidcAccount($provider, 'subject-1');
    $started = oidcStart($provider);
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => 'another-nonce']);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
});

// Task review M5, OpenID Connect Core 1.0, 3.1.3.7 items 4 and 5: a token for
// several audiences must name this client as the authorised party, and an
// authorised party that is present must be this client.
it('checks the authorised party of a token with several audiences', function (array $claims, bool $accepted) {
    $provider = oidcProvider();
    $user = oidcAccount($provider, 'subject-1');

    $response = oidcSignIn($provider, ['sub' => 'subject-1', ...$claims]);

    if ($accepted) {
        $response->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
    } else {
        $response->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
        $this->assertGuest();
    }
})->with([
    'several audiences, no azp' => [['aud' => [OIDC_CLIENT_ID, 'other-client']], false],
    'several audiences, azp of another client' => [['aud' => [OIDC_CLIENT_ID, 'other-client'], 'azp' => 'other-client'], false],
    'one audience, azp of another client' => [['azp' => 'other-client'], false],
    'several audiences, azp of this client' => [['aud' => [OIDC_CLIENT_ID, 'other-client'], 'azp' => OIDC_CLIENT_ID], true],
    'one audience in a list, no azp' => [['aud' => [OIDC_CLIENT_ID]], true],
]);

it('rejects a token signed by an unknown key', function () {
    $provider = oidcProvider();
    oidcAccount($provider, 'subject-1');
    $started = oidcStart($provider);
    // Another key, with the kid of the provider's key: the signature does not verify.
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']], FakeIdp::key('RS256', 'attacker'), ['kid' => 'test-key-1']);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
});

it('rejects a token signed with the client secret or without a signature', function (string $alg, array $announced) {
    // Long enough for an HS256 key (task review M2): a short secret is refused by the
    // library already, and the test would not show the check of the algorithm.
    $secret = 'synthetic-client-secret-long-enough-for-hs256-48b';
    // Some providers announce HS256 themselves (Keycloak does): then only the allowlist stops it.
    $provider = oidcProvider(attributes: ['client_secret' => $secret], discovery: ['id_token_signing_alg_values_supported' => $announced]);
    oidcAccount($provider, 'subject-1');
    $started = oidcStart($provider);
    $key = $alg === 'HS256'
        ? JWKFactory::createFromSecret($secret, ['alg' => 'HS256', 'kid' => 'test-key-1'])
        : JWKFactory::createNoneKey();
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']], $key, ['alg' => $alg]);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
})->with([
    'HS256' => ['HS256', ['RS256']],
    'HS256, announced by the provider' => ['HS256', ['RS256', 'HS256']],
    'none' => ['none', ['RS256']],
]);

it('refuses a provider whose discovery document names another issuer', function () {
    $provider = oidcProvider(discovery: ['issuer' => 'https://evil.example.net/']);

    $this->post(route('oidc.start', ['provider' => 'home']))->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
});

it('ignores an id token in the callback parameters and uses only the code', function () {
    $provider = oidcProvider();
    oidcAccount($provider, 'subject-1');
    $victim = oidcAccount($provider, 'victim');
    $started = oidcStart($provider);
    $forged = FakeIdp::sign(['iss' => $provider->issuer, 'aud' => OIDC_CLIENT_ID, 'sub' => 'victim', 'nonce' => $started['nonce'], 'iat' => time(), 'exp' => time() + 60], FakeIdp::key(), ['alg' => 'RS256', 'kid' => 'test-key-1']);
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'subject-1', 'nonce' => $started['nonce']]);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state'], 'id_token' => $forged]))->assertRedirect(route('home'));

    $this->assertAuthenticated();
    expect(auth()->id())->not->toBe($victim->id);
});

it('refuses a locked account and a sign-in without an account', function () {
    $provider = oidcProvider();
    $locked = oidcAccount($provider, 'locked');
    $locked->forceFill(['locked_at' => now()])->save();

    oidcSignIn($provider, ['sub' => 'locked'])->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
    oidcSignIn($provider, ['sub' => 'nobody'])->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('oidc.no_account')]);
    $this->assertGuest();
});

// Task review M1: redeeming an invitation with the identity of a locked account
// adopts that identity; the locked account must not be signed in that way either.
it('refuses a locked account that redeems an invitation with its identity', function () {
    $provider = oidcProvider();
    $locked = oidcAccount($provider, 'locked');
    $locked->forceFill(['locked_at' => now()])->save();
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    oidcSignIn($provider, ['sub' => 'locked'], ['intent' => 'redeem', 'token' => $token])
        ->assertRedirect(route('invite.show'))->assertSessionHasErrors(['token' => __('oidc.failed')]);

    $this->assertGuest();
    expect(AuditEntry::query()->where('action', AuditAction::InvitationRedeemed->value)->exists())->toBeFalse();
});

it('refuses a callback the provider answered with an error', function () {
    $provider = oidcProvider();
    $started = oidcStart($provider);

    $this->get(route('oidc.callback', ['provider' => 'home', 'error' => 'access_denied', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
});

it('redeems an invitation with an oidc identity', function () {
    $provider = oidcProvider();
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    oidcSignIn($provider, ['sub' => 'new-person', 'preferred_username' => 'kim'], ['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));

    $user = auth()->user();
    expect($user)->toBeInstanceOf(User::class)
        ->and(Identity::query()->where('provider_key', $provider->key())->where('subject', 'new-person')->value('user_id'))->toBe($user->id);
});

it('sends a used invitation back to the invitation page', function () {
    $provider = oidcProvider();
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    oidcSignIn($provider, ['sub' => 'first'], ['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));
    auth()->logout();

    oidcSignIn($provider, ['sub' => 'second'], ['intent' => 'redeem', 'token' => $token])
        ->assertRedirect(route('invite.show'))->assertSessionHasErrors('token');
    $this->assertGuest();
});

it('answers 501 for the link intent of task 16', function () {
    $provider = oidcProvider();
    $flow = OidcFlow::begin(session()->driver(), $provider, OidcFlow::LINK);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $flow->state]))->assertStatus(501);
});

it('refuses intents other than sign-in and redeem at the start', function () {
    oidcProvider();

    $this->post(route('oidc.start', ['provider' => 'home']), ['intent' => 'link'])->assertSessionHasErrors('intent');
    $this->post(route('oidc.start', ['provider' => 'home']), ['intent' => 'redeem'])->assertSessionHasErrors('token');
});

it('never hands the subject of a new issuer to an account of the old one (security review)', function () {
    $operator = User::factory()->operator()->create();
    $provider = oidcProvider();
    $victim = oidcAccount($provider, 'admin-sub', User::factory()->operator()->create());

    // The issuer cannot move while the identity exists ...
    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::OidcProvider))
        ->put(route('settings.oidc.update', $provider->id), oidcForm(['slug' => 'home', 'issuer' => 'https://evil.example.net/', 'client_secret' => '']))
        ->assertSessionHasErrors('issuer');
    auth()->logout();

    // ... so a token of another issuer with that sub is refused (issuer check of the ID token).
    $started = oidcStart($provider);
    fakeIdp()->willIssue($provider->issuer, ['sub' => 'admin-sub', 'iss' => 'https://evil.example.net/', 'nonce' => $started['nonce']]);
    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
    $this->assertGuest();
    expect($provider->fresh()?->issuer)->not->toBe('https://evil.example.net/')
        ->and($victim->identities()->count())->toBe(1);
});

it('sends an administrator to the second factor even when the provider is trusted', function () {
    $provider = oidcProvider(attributes: ['mfa_trust' => UpstreamMfaTrust::TrustUpstream]);
    $operator = User::factory()->operator()->create();
    withConfirmedTotp($operator);
    oidcAccount($provider, 'op', $operator);

    oidcSignIn($provider, ['sub' => 'op', 'amr' => ['pwd', 'otp']])->assertRedirect();

    $this->get(route('dashboard'))->assertRedirect(route('mfa.challenge'));
});
