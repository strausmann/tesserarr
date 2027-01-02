<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Http\Controllers\Account\PasskeyDeleteController;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LinkIntent;
use App\Identity\LinkIntentService;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Identity\Oidc\OidcFlow;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\ConfirmationProof;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Support\WebAuthn;

/*
| Linking more sign-in methods to the own account (task 16, Spec 9.2, 16.14):
| several OIDC providers, Plex and the header of a proxy; unlinking them; and
| an account that always keeps one way in. Linking uses up a fresh second
| factor of its own (action `link_identity`, ConfirmationProof) and a
| LinkIntent; the callbacks bind and sign nobody in.
*/

/** An account without a password whose only way in is one passkey: the Passkey-only account. */
function passkeyOnlyAccount(): array
{
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    $authenticator = registerPasskeyFor($user);

    return [$user, $authenticator];
}

/** The account with the OIDC identity $sub at $provider (bound as an invitation does). */
function linkedToOidc(User $user, OidcProvider $provider, string $sub): User
{
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $sub), AttachReason::Invited);

    return $user;
}

/**
 * Keeps the session id for the next requests, with what the test put into
 * the session so far saved under it: the request loads the saved session by
 * the id of the cookie, and a value that was only in memory would lose against it.
 */
function keepSession(): void
{
    session()->save();
    keepSessionId();
}

/** A fresh proof of $user for linking, as the confirmation dialog leaves it. */
function linkProof(User $user): array
{
    return confirmedFor($user, SecurityAction::LinkIdentity);
}

/** Signs $user in with a fresh proof for linking, saved in the session so the next request finds it. */
function signedInWithLinkProof(User $user): void
{
    test()->actingAs($user)->withSession(linkProof($user));
    keepSession();
}

/**
 * Starts linking $provider for $user, the proof given to the session. The
 * session keeps its id between the requests (the intent is bound to it).
 *
 * @return array{state: string, nonce: string, response: TestResponse}
 */
function startOidcLink(User $user, OidcProvider $provider, bool $proof = true): array
{
    test()->actingAs($user);
    if ($proof) {
        test()->withSession(linkProof($user));
    }
    keepSession();
    $response = test()->post(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug]);
    $response->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return ['state' => (string) ($query['state'] ?? ''), 'nonce' => (string) ($query['nonce'] ?? ''), 'response' => $response];
}

/** The provider's answer to a link flow: an ID token with $claims, the callback with a code. */
function oidcLinkCallback(OidcProvider $provider, array $started, array $claims): TestResponse
{
    session()->save();
    fakeIdp()->willIssue($provider->issuer, array_merge(['nonce' => $started['nonce']], $claims));

    return test()->get(route('oidc.callback', ['provider' => $provider->slug, 'code' => 'synthetic-code', 'state' => $started['state']]));
}

describe('an OIDC provider', function () {
    it('says that the provider does not answer when the way back cannot ask it', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $started = startOidcLink($user, $provider);
        allProviderPlacesTaken();

        oidcLinkCallback($provider, $started, ['sub' => 'link-sub-1'])->assertRedirect(route('account'))->assertSessionHasErrors(['link' => __('auth.provider_busy')]);

        expect(Identity::query()->count())->toBe(0);
    });

    it('links an oidc identity to a passkey-only account after a fresh passkey assertion', function () {
        [$user, $authenticator] = passkeyOnlyAccount();
        $provider = oidcProvider();
        // The whole confirmation, with the passkey of the account (not a proof put into the session).
        $options = $this->getJson('/confirmation/link_identity/passkey/options')->assertOk()->json('options');
        $this->postJson('/confirmation/link_identity/passkey', ['credential' => $authenticator->assert($options)])->assertOk()->assertJson(['confirmed' => true, 'kind' => 'passkey']);
        keepSession();

        $response = $this->post(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug]);
        $response->assertRedirect();
        $url = (string) $response->headers->get('Location');
        expect($url)->toStartWith($provider->issuer);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        // Nobody is signed in by the callback: the session stays the account's, the proof of a first factor stays unwritten.
        fakeIdp()->willIssue($provider->issuer, ['nonce' => $query['nonce'], 'sub' => 'link-sub-1', 'email' => 'person@idp.example.org']);
        $this->get(route('oidc.callback', ['provider' => $provider->slug, 'code' => 'synthetic-code', 'state' => $query['state']]))
            ->assertRedirect(route('account'));

        $this->assertAuthenticatedAs($user);
        $identity = Identity::query()->where('user_id', $user->id)->sole();
        expect($identity->method)->toBe('oidc')
            ->and($identity->provider_key)->toBe($provider->key())
            ->and($identity->subject)->toBe('link-sub-1')
            ->and($identity->requires_own_factor)->toBeFalse()
            ->and($identity->email)->toBe('person@idp.example.org')
            ->and(session('mfa.upstream_bootstrap'))->toBeNull()
            ->and(LinkIntent::query()->sole()->used_at)->not->toBeNull()
            ->and(session()->has(LinkIntentService::SESSION_KEY))->toBeFalse();
    });

    it('links two oidc providers to one user and signs in with each of them', function () {
        [$user] = passkeyOnlyAccount();
        $home = oidcProvider('home');
        $firm = oidcProvider('firm');

        $started = startOidcLink($user, $home);
        oidcLinkCallback($home, $started, ['sub' => 'home-sub'])->assertRedirect(route('account'));
        $started = startOidcLink($user, $firm);
        oidcLinkCallback($firm, $started, ['sub' => 'firm-sub'])->assertRedirect(route('account'));

        expect(Identity::query()->where('user_id', $user->id)->pluck('provider_key')->all())->toEqualCanonicalizing([$home->key(), $firm->key()]);

        foreach ([[$home, 'home-sub'], [$firm, 'firm-sub']] as [$provider, $sub]) {
            auth()->logout();
            $this->flushSession();
            oidcSignIn($provider, ['sub' => $sub])->assertRedirect(route('home'));
            $this->assertAuthenticatedAs($user);
        }
    });

    it('refuses linking without a fresh proof', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();

        $this->actingAs($user)->postJson(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug])
            ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'link_identity']);

        expect(LinkIntent::query()->count())->toBe(0);
    });

    it('refuses linking with the proof of another change or a first-factor offer', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $this->actingAs($user);

        // A proof of another action does not count.
        $this->withSession(confirmedFor($user, SecurityAction::PgpKey))
            ->postJson(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug])->assertForbidden();

        // The password and upstream offers only set up a first factor: the service refuses them too.
        foreach ([ProofKind::PasswordBootstrap, ProofKind::UpstreamBootstrap] as $kind) {
            $proof = new ConfirmationProof($kind, (int) $user->id, SecurityAction::LinkIdentity, CarbonImmutable::now(), 'n');
            expect(fn () => app(LinkIntentService::class)->begin($user, $proof, LoginMethod::Oidc, (int) $provider->id, session()->driver()))
                ->toThrow(LinkRefused::class);
        }
        expect(LinkIntent::query()->count())->toBe(0);
    });

    it('does not open other password.confirm routes after a link confirmation', function () {
        $user = User::factory()->withRole(Roles::OPERATOR)->create(['password' => null]);
        registerPasskeyFor($user);
        $secret = withConfirmedTotp($user);
        $provider = oidcProvider();

        startOidcLink($user, $provider);

        // The link used up its proof and wrote nothing the password routes read.
        expect(session('auth.password_confirmed_at'))->toBeNull();
        // With the second factor switched off or a token issued, the proof of those changes is still asked for.
        $this->deleteJson(route('two-factor.disable'))->assertForbidden()->assertJson(['error' => 'confirmation_required']);
        $this->postJson('/api/v1/app/tokens', ['name' => 'T', 'permissions' => ['catalog.browse'], 'expires' => '90'], ['X-Requested-With' => 'tesserarr'])
            ->assertForbidden()->assertJson(['error' => 'confirmation_required']);
        expect($user->fresh()?->two_factor_secret)->not->toBeNull()->and(totpCode($secret))->not->toBe('');
    });

    it('rejects a link callback from a provider other than the one in the intent', function () {
        [$user] = passkeyOnlyAccount();
        $first = oidcProvider('first');
        $second = oidcProvider('second');
        startOidcLink($user, $first);
        // A flow of the second provider with the intent `link`, as if the browser were sent there instead.
        $flow = OidcFlow::begin(session()->driver(), $second, OidcFlow::LINK);

        oidcLinkCallback($second, ['state' => $flow->state, 'nonce' => $flow->nonce], ['sub' => 'other-sub'])
            ->assertRedirect(route('account'))->assertSessionHasErrors(['link' => __('identities.refused.mismatch')]);

        // The refusal does not give the intent back: it is used up for good (also in the OIDC path with its outer transaction).
        expect(Identity::query()->count())->toBe(0)
            ->and(LinkIntent::query()->where('target_provider_id', $first->id)->sole()->used_at)->not->toBeNull()
            ->and(AuditEntry::query()->where('action', AuditAction::IdentityLinked->value)->count())->toBe(0);
    });

    it('keeps a link intent used up after a refused answer of the provider', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        linkedToOidc(User::factory()->withRole(Roles::USER)->create(), $provider, 'taken-elsewhere');
        $started = startOidcLink($user, $provider);

        oidcLinkCallback($provider, $started, ['sub' => 'taken-elsewhere'])->assertSessionHasErrors(['link' => __('identities.refused.taken')]);

        expect(LinkIntent::query()->where('user_id', $user->id)->sole()->used_at)->not->toBeNull();
    });

    it('consumes a link intent once and rejects it after 5 minutes', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $started = startOidcLink($user, $provider);
        $mark = session(LinkIntentService::SESSION_KEY);
        oidcLinkCallback($provider, $started, ['sub' => 'once-sub'])->assertRedirect(route('account'))->assertSessionHasNoErrors();
        expect(Identity::query()->count())->toBe(1);

        // The same intent again, with its mark put back and a new flow: used already.
        session([LinkIntentService::SESSION_KEY => $mark]);
        $flow = OidcFlow::begin(session()->driver(), $provider, OidcFlow::LINK);
        oidcLinkCallback($provider, ['state' => $flow->state, 'nonce' => $flow->nonce], ['sub' => 'twice-sub'])
            ->assertSessionHasErrors(['link' => __('identities.refused.no_intent')]);
        expect(Identity::query()->count())->toBe(1);

        // An intent older than five minutes is none (the same account, another provider: the first is linked already).
        $late = oidcProvider('late');
        $started = startOidcLink($user, $late);
        $this->travel(LinkIntentService::TTL_SECONDS + 1)->seconds();
        expect(app(LinkIntentService::class)->pending(session()->driver(), $user, LoginMethod::Oidc))->toBeNull();
        oidcLinkCallback($late, $started, ['sub' => 'late-sub'])->assertSessionHasErrors(['link' => __('identities.refused.no_intent')]);
        $this->travelBack();
        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(1);
    });

    it('binds the intent to the session, the account and the target', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        startOidcLink($user, $provider);
        $service = app(LinkIntentService::class);
        $session = session()->driver();
        $stranger = User::factory()->create();

        expect($service->pending($session, $user, LoginMethod::Oidc))->not->toBeNull()
            // Another target than the one asked for.
            ->and($service->pending($session, $user, LoginMethod::Plex))->toBeNull()
            // Another account.
            ->and($service->pending($session, $stranger, LoginMethod::Oidc))->toBeNull();
        // Another session, with the stolen mark.
        $mark = $session->get(LinkIntentService::SESSION_KEY);
        $session->setId(str_repeat('b', 40));
        $session->put(LinkIntentService::SESSION_KEY, $mark);
        expect($service->pending($session, $user, LoginMethod::Oidc))->toBeNull();
    });

    it('refuses to bind (provider, sub) already bound to another user without naming that user', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $owner = linkedToOidc(User::factory()->withRole(Roles::USER)->create(['username' => 'previous-owner']), $provider, 'taken-sub');

        $started = startOidcLink($user, $provider);
        $response = oidcLinkCallback($provider, $started, ['sub' => 'taken-sub'])
            ->assertRedirect(route('account'))->assertSessionHasErrors(['link' => __('identities.refused.taken')]);

        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(0)
            ->and(Identity::query()->where('user_id', $owner->id)->count())->toBe(1)
            ->and((string) json_encode(session('errors')?->getBag('default')->all()))->not->toContain('previous-owner')
            ->and((string) $response->getContent())->not->toContain('previous-owner');
    });

    it('allows one identity per provider and account', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        linkedToOidc($user, $provider, 'first-sub');

        // Not even offered: the intent is refused before the person is sent away.
        test()->actingAs($user)->withSession(linkProof($user));
        $this->post(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug])
            ->assertSessionHasErrors(['link' => __('identities.refused.provider_taken')]);

        // And a callback that arrives anyway binds nothing.
        $intent = LinkIntent::query()->forceCreate([
            'user_id' => $user->id,
            'session_id_hash' => LinkIntentService::sessionHash(session()->driver()),
            'target_method' => 'oidc',
            'target_provider_id' => $provider->id,
            'token_hash' => LinkIntentService::hashOf('t'),
            'expires_at' => now()->addMinutes(5),
        ]);
        $claim = new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'second-sub');
        expect(fn () => app(IdentityLinker::class)->link($user, $intent, $claim))->toThrow(LinkRefused::class, LinkRefused::PROVIDER_TAKEN);
        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(1);
    });

    it('refuses a provider that is switched off or unknown', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider(attributes: ['enabled' => false]);
        $this->actingAs($user)->withSession(linkProof($user));

        $this->post(route('account.identities.link'), ['method' => 'oidc', 'provider' => $provider->slug])->assertNotFound();
        $this->post(route('account.identities.link'), ['method' => 'oidc', 'provider' => 'unknown'])->assertNotFound();
        $this->post(route('account.identities.link'), ['method' => 'oidc'])->assertSessionHasErrors('provider');
        $this->post(route('account.identities.link'), ['method' => 'password'])->assertSessionHasErrors('method');

        $proof = new ConfirmationProof(ProofKind::Passkey, (int) $user->id, SecurityAction::LinkIdentity, CarbonImmutable::now(), 'n');
        foreach ([[LoginMethod::Oidc, (int) $provider->id], [LoginMethod::Oidc, null], [LoginMethod::Plex, null], [LoginMethod::Header, null], [LoginMethod::Password, null], [LoginMethod::Passkey, null]] as [$method, $id]) {
            expect(fn () => app(LinkIntentService::class)->begin($user, $proof, $method, $id, session()->driver()))->toThrow(LinkRefused::class, LinkRefused::UNAVAILABLE);
        }
    });

    it('signs nobody in when a link callback arrives without a signed-in account', function () {
        $provider = oidcProvider();
        $flow = OidcFlow::begin(session()->driver(), $provider, OidcFlow::LINK);

        oidcLinkCallback($provider, ['state' => $flow->state, 'nonce' => $flow->nonce], ['sub' => 'stray-sub'])->assertRedirect(route('login'));

        $this->assertGuest();
        expect(Identity::query()->count())->toBe(0);
    });

    it('does not bind when the provider answers with an error or the token does not verify', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $started = startOidcLink($user, $provider);

        $this->get(route('oidc.callback', ['provider' => $provider->slug, 'error' => 'access_denied', 'state' => $started['state']]))
            ->assertSessionHasErrors(['link' => __('identities.refused.failed')]);

        $started = startOidcLink($user, $provider);
        // A token for another nonce is no answer to this flow.
        oidcLinkCallback($provider, ['state' => $started['state'], 'nonce' => 'not-the-nonce'], ['sub' => 'forged-sub'])
            ->assertSessionHasErrors(['link' => __('identities.refused.failed')]);

        expect(Identity::query()->count())->toBe(0);
    });
});

describe('Plex', function () {
    beforeEach(function () {
        fakePlex();
        enablePlex();
    });

    it('links the plex account of the person who approves, and signs nobody in', function () {
        [$user] = passkeyOnlyAccount();
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();

        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertRedirect();
        fakePlex()->approve();
        $this->get(route('plex.callback'))->assertRedirect(route('account'))->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $identity = Identity::query()->where('user_id', $user->id)->sole();
        expect($identity->method)->toBe('plex')->and($identity->provider_key)->toBe('plex')->and($identity->subject)->toBe('4711')
            ->and(session('mfa.upstream_bootstrap'))->toBeNull()
            ->and(session()->has('plex.pin'))->toBeFalse()
            ->and(AuditEntry::query()->where('action', AuditAction::IdentityLinked->value)->count())->toBe(1);
    });

    it('refuses a plex account that belongs to another user, and a person who did not approve', function () {
        [$user] = passkeyOnlyAccount();
        plexAccount(4711);
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();

        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertRedirect();
        fakePlex()->approve();
        $this->get(route('plex.callback'))->assertSessionHasErrors(['link' => __('identities.refused.taken')]);

        $this->withSession(linkProof($user));
        keepSession();
        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertRedirect();
        $this->get(route('plex.callback'))->assertSessionHasErrors(['link' => __('identities.refused.not_approved')]);

        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(0);
    });

    it('binds nothing when the link pin is answered without a signed-in account or without an intent', function () {
        [$user] = passkeyOnlyAccount();
        $this->post(route('plex.start'))->assertRedirect();
        session(['plex.pin' => [...session('plex.pin'), 'intent' => 'link']]);
        fakePlex()->approve();
        auth()->logout();
        $this->get(route('plex.callback'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Signed in, but nobody asked for a link: no intent, nothing bound.
        $this->actingAs($user)->post(route('plex.start'))->assertRedirect();
        session(['plex.pin' => [...session('plex.pin'), 'intent' => 'link']]);
        fakePlex()->approve();
        $this->get(route('plex.callback'))->assertSessionHasErrors(['link' => __('identities.refused.no_intent')]);

        expect(Identity::query()->count())->toBe(0);
    });

    it('says that the provider does not answer when no request to it is free to start', function () {
        [$user] = passkeyOnlyAccount();
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();
        allProviderPlacesTaken();

        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertSessionHasErrors(['link' => __('auth.provider_busy')]);

        expect(Identity::query()->count())->toBe(0);
    });

    it('says that plex does not answer when the way back cannot ask it', function () {
        [$user] = passkeyOnlyAccount();
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();
        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertRedirect();
        allProviderPlacesTaken();

        $this->get(route('plex.callback'))->assertRedirect(route('account'))->assertSessionHasErrors(['link' => __('auth.provider_busy')]);

        expect(Identity::query()->count())->toBe(0);
    });

    it('refuses to start while plex sign-in is switched off', function () {
        [$user] = passkeyOnlyAccount();
        app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test'));
        $this->actingAs($user)->withSession(linkProof($user));

        $this->post(route('account.identities.link'), ['method' => 'plex'])->assertSessionHasErrors(['link' => __('identities.refused.unavailable')]);

        expect(Identity::query()->count())->toBe(0);
    });
});

describe('the header of a proxy', function () {
    beforeEach(function () {
        enableHeaderAuth();
    });

    it('links the header identity at the next entry of the signed-in account', function () {
        [$user] = passkeyOnlyAccount();
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();

        $this->post(route('account.identities.link'), ['method' => 'header'])->assertRedirect(route('header.enter'));
        headerEntry(['Remote-User-Id' => 'portal-user-9'])->assertRedirect(route('account'));

        $this->assertAuthenticatedAs($user);
        $identity = Identity::query()->where('user_id', $user->id)->sole();
        expect($identity->method)->toBe('header')->and($identity->provider_key)->toBe('header:remote-user-id')->and($identity->subject)->toBe('portal-user-9')
            ->and(session('mfa.upstream_bootstrap'))->toBeNull()
            ->and(session()->has(LinkIntentService::SESSION_KEY))->toBeFalse();

        // One attempt: the next entry is an ordinary sign-in again.
        auth()->logout();
        headerEntry(['Remote-User-Id' => 'portal-user-10'])->assertRedirect(route('login'));
        expect(Identity::query()->count())->toBe(1);
    });

    it('uses up the pending header link with a refused attempt, also while staying signed in', function () {
        [$user] = passkeyOnlyAccount();
        headerAccount('portal-user-9', User::factory()->withRole(Roles::USER)->create());
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();
        $this->post(route('account.identities.link'), ['method' => 'header'])->assertRedirect();

        headerEntry(['Remote-User-Id' => 'portal-user-9'])->assertSessionHasErrors(['link' => __('identities.refused.taken')]);
        expect(session()->has(LinkIntentService::SESSION_KEY))->toBeFalse();

        // A second entry is no second attempt: an ordinary entry that binds nothing (it has no account for this subject).
        headerEntry(['Remote-User-Id' => 'portal-user-10'])->assertSessionDoesntHaveErrors('link');
        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(0);
        $this->assertAuthenticatedAs($user);
    });

    it('ignores link_pending=header after 5 minutes', function () {
        [$user] = passkeyOnlyAccount();
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();
        $this->post(route('account.identities.link'), ['method' => 'header'])->assertRedirect();
        expect(session(LinkIntentService::SESSION_KEY))->toMatchArray(['method' => 'header']);

        $this->travel(LinkIntentService::TTL_SECONDS + 1)->seconds();
        // The entry is now an ordinary sign-in of the portal's subject: it has no account, and binds nothing.
        headerEntry(['Remote-User-Id' => 'portal-user-9'])->assertRedirect(route('login'));

        expect(Identity::query()->count())->toBe(0);
    });

    it('refuses a header subject that belongs to another account, and says nothing about whose', function () {
        [$user] = passkeyOnlyAccount();
        headerAccount('portal-user-9', User::factory()->withRole(Roles::USER)->create(['username' => 'previous-owner']));
        $this->actingAs($user)->withSession(linkProof($user));
        keepSession();
        $this->post(route('account.identities.link'), ['method' => 'header'])->assertRedirect();

        $response = headerEntry(['Remote-User-Id' => 'portal-user-9'])->assertRedirect(route('account'))
            ->assertSessionHasErrors(['link' => __('identities.refused.taken')]);

        expect((string) $response->getContent())->not->toContain('previous-owner')
            ->and(Identity::query()->where('user_id', $user->id)->count())->toBe(0);
    });
});

describe('unlinking and keeping one way in', function () {
    it('lets an identity go when another sign-in method is left, and logs it without the sub', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $identity = linkedToOidc($user, $provider, 'secret-looking-sub')->identities()->sole();
        signedInWithLinkProof($user);

        $this->delete(route('account.identities.destroy', $identity))->assertRedirect()->assertSessionHasNoErrors();

        expect(Identity::query()->count())->toBe(0);
        $entry = AuditEntry::query()->where('action', AuditAction::IdentityUnlinked->value)->sole();
        expect($entry->context)->toBe(['method' => 'oidc', 'provider' => (int) $provider->id, 'sub_sha256' => substr(hash('sha256', 'secret-looking-sub'), 0, 16)]);
    });

    it('refuses to remove the last sign-in method', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        $identity = linkedToOidc($user, oidcProvider(), 'only-sub')->identities()->sole();
        $this->actingAs($user)->withSession(linkProof($user));

        $this->deleteJson(route('account.identities.destroy', $identity))->assertUnprocessable()->assertJson(['error' => 'last_login_method']);

        expect(Identity::query()->count())->toBe(1)
            ->and(AuditEntry::query()->where('action', AuditAction::IdentityUnlinked->value)->count())->toBe(0);
    });

    it('asks for a fresh proof to unlink, and for nothing of another account', function () {
        $user = User::factory()->withRole(Roles::USER)->create();
        $identity = linkedToOidc($user, oidcProvider(), 'sub-a')->identities()->sole();
        $stranger = User::factory()->withRole(Roles::USER)->create();
        $this->actingAs($user);

        $this->deleteJson(route('account.identities.destroy', $identity))->assertForbidden()->assertJson(['error' => 'confirmation_required']);
        $this->actingAs($stranger)->withSession(linkProof($stranger))->deleteJson(route('account.identities.destroy', $identity))->assertNotFound();
        $this->actingAs($user)->deleteJson(route('account.identities.destroy', 999999))->assertNotFound();

        expect(Identity::query()->count())->toBe(1);
    });

    it('counts a set password, a passkey and an identity as one way each', function () {
        $guard = app(LoginMethodGuard::class);
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        expect($guard->methods($user))->toBe(0);

        $user->forceFill(['password' => 'a-long-password-1'])->save();
        expect($guard->methods($user))->toBe(1);

        linkedToOidc($user, oidcProvider(), 'count-sub');
        expect($guard->methods($user))->toBe(2);

        // A password is a way: removing the only identity is fine; removing the password with nothing else is not.
        expect(fn () => $guard->assertKeepsOne($user, fn () => $user->forceFill(['password' => null])->save()))->not->toThrow(LastLoginMethodProtected::class);
        expect($guard->methods($user->fresh()))->toBe(1);
        expect(fn () => $guard->assertKeepsOne($user->fresh(), fn () => Identity::query()->where('user_id', $user->id)->delete()))->toThrow(LastLoginMethodProtected::class);
        expect($guard->methods($user->fresh()))->toBe(1);
    });

    it('does not count a method that cannot sign in', function () {
        $guard = app(LoginMethodGuard::class);
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        $home = oidcProvider('home');
        $firm = oidcProvider('firm');
        linkedToOidc($user, $home, 'one');
        linkedToOidc($user, $firm, 'two');
        expect($guard->methods($user))->toBe(2);

        // A disabled provider is no way in: the other identity is the last one.
        $firm->forceFill(['enabled' => false])->save();
        expect($guard->methods($user))->toBe(1);
        $identity = $user->identities()->where('provider_key', $home->key())->sole();
        $this->actingAs($user)->withSession(linkProof($user));
        $this->deleteJson(route('account.identities.destroy', $identity))->assertUnprocessable()->assertJson(['error' => 'last_login_method']);

        // A switched-off sign-in method does not count either: passkeys, password, plex.
        app(Settings::class)->set('login.passkey.enabled', false, Actor::cli('test'));
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$user->id, 'credential' => []]);
        expect($guard->methods($user))->toBe(1);
    });

    it('counts the password, Plex and the header only while the operator has them switched on', function () {
        $guard = app(LoginMethodGuard::class);
        $settings = app(Settings::class);
        $set = fn (LoginMethod $m, bool $on) => $settings->set(LoginMethodSettings::key($m), $on, Actor::cli('test'));
        $user = User::factory()->withRole(Roles::USER)->create(['password' => 'a-long-password-1']);
        plexAccount(4711, $user);
        headerAccount('portal-user-77', $user);
        $set(LoginMethod::Plex, true);
        $set(LoginMethod::Header, true);
        enableHeaderAuth();
        expect($guard->methods($user))->toBe(3);

        // Each switch takes away exactly its own way in.
        $set(LoginMethod::Password, false);
        expect($guard->methods($user))->toBe(2);
        $set(LoginMethod::Plex, false);
        expect($guard->methods($user))->toBe(1);
        $set(LoginMethod::Header, false);
        expect($guard->methods($user))->toBe(0);
        $set(LoginMethod::Plex, true);
        expect($guard->methods($user))->toBe(1);
    });

    it('refuses to unlink the only working identity next to a header identity of an old namespace', function () {
        app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Header), true, Actor::cli('test'));
        [$user] = passkeyOnlyAccount();
        $user->passkeys()->delete();
        $identity = linkedToOidc($user, oidcProvider(), 'working-sub')->identities()->sole();
        headerAccount('portal-user-5', $user, 'old-subject-header');
        enableHeaderAuth();
        $this->actingAs($user)->withSession(linkProof($user));

        $this->deleteJson(route('account.identities.destroy', $identity))->assertUnprocessable()->assertJson(['error' => 'last_login_method']);

        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(2);
    });

    it('refuses to unlink the only working identity next to a header identity without a trusted proxy', function () {
        app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Header), true, Actor::cli('test'));
        [$user] = passkeyOnlyAccount();
        $user->passkeys()->delete();
        $identity = linkedToOidc($user, oidcProvider(), 'working-sub')->identities()->sole();
        headerAccount('portal-user-5', $user);
        // A secret but no trusted proxy: the middleware refuses every entry (untrusted peer).
        enableHeaderAuth();
        config(['tesserarr.header_auth.proxies' => []]);
        $this->actingAs($user)->withSession(linkProof($user));

        $this->deleteJson(route('account.identities.destroy', $identity))->assertUnprocessable()->assertJson(['error' => 'last_login_method']);

        expect(Identity::query()->where('user_id', $user->id)->count())->toBe(2);
    });

    it('does not count a header identity of an old namespace or of a header setup that does not load', function () {
        $guard = app(LoginMethodGuard::class);
        app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Header), true, Actor::cli('test'));
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        headerAccount('portal-user-5', $user, 'remote-user-id');
        enableHeaderAuth();
        expect($guard->methods($user))->toBe(1);

        // The operator names another subject header: the old identity is never found again.
        enableHeaderAuth(['headers' => ['subject' => 'X-Other-Subject']]);
        expect($guard->methods($user))->toBe(0);

        // Without the shared secret the method is not set up and refuses every entry.
        enableHeaderAuth(['secret' => '']);
        expect($guard->methods($user))->toBe(0);
        enableHeaderAuth();
        expect($guard->methods($user))->toBe(1);

        // A header setup that cannot load counts nothing.
        config(['tesserarr.header_auth' => ['secret' => 'short']]);
        expect($guard->methods($user))->toBe(0);
    });

    it('refuses to delete the last passkey through DELETE /user/passkeys/{id}', function () {
        [$user] = passkeyOnlyAccount();
        $passkey = $user->passkeys()->sole();
        $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RemovePasskey));

        $this->deleteJson(route('passkey.destroy', $passkey))->assertUnprocessable()->assertJson(['error' => 'last_login_method']);

        expect($user->passkeys()->count())->toBe(1);
    });

    it('deletes a passkey while another sign-in method is left', function () {
        [$user] = passkeyOnlyAccount();
        $passkey = $user->passkeys()->sole();
        linkedToOidc($user, oidcProvider(), 'kept-sub');
        $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RemovePasskey));

        $this->delete(route('passkey.destroy', $passkey))->assertRedirect()->assertSessionHasNoErrors();

        expect($user->passkeys()->count())->toBe(0);
        // Removing a passkey of another account is refused like an unknown one (404, no hint that it exists).
        $other = User::factory()->create();
        $foreign = registerPasskeyFor($other) ? $other->passkeys()->sole() : null;
        $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', $foreign))->assertNotFound();
        // The same answer as for an id that does not exist: nothing tells that the passkey is there.
        $this->withSession(confirmedFor($user, SecurityAction::RemovePasskey))->deleteJson(route('passkey.destroy', 999999))->assertNotFound();
    });

    it('routes passkey.destroy to the guarded controller', function () {
        $route = Route::getRoutes()->getByName('passkey.destroy');

        expect($route?->getActionName())->toBe(PasskeyDeleteController::class.'@destroy')
            ->and($route?->methods())->toContain('DELETE')
            ->and($route?->uri())->toBe('user/passkeys/{passkey}');
    });

    it('routes passkey.destroy to the guarded controller after route:cache', function () {
        $cache = tempnam(sys_get_temp_dir(), 'routes');
        $env = ['APP_ENV' => 'testing', 'APP_ROUTES_CACHE' => $cache];
        $cached = Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'route:cache']);
        try {
            expect($cached->successful())->toBeTrue($cached->errorOutput().$cached->output());
            $list = Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'route:list', '--json', '--name=passkey.destroy']);
            $routes = json_decode($list->output(), true);

            expect($routes)->toHaveCount(1)
                ->and($routes[0]['action'] ?? null)->toBe(PasskeyDeleteController::class.'@destroy');
        } finally {
            @unlink($cache);
        }
    });

    it('rejects a passkey assertion of another account as proof', function () {
        [$alice] = passkeyOnlyAccount();
        auth()->logout();
        $this->flushSession();
        [, $bobsAuthenticator] = passkeyOnlyAccount();
        // Options without a list of allowed credentials (as for a discoverable passkey): the library alone
        // would take Bob's passkey, so only the account passed to VerifyPasskey refuses it.
        $options = app(GenerateVerificationOptions::class)(null);
        $this->actingAs($alice)->withSession(['confirmation.passkey_options.link_identity' => WebAuthn::toJson($options)]);

        $this->postJson('/confirmation/link_identity/passkey', ['credential' => $bobsAuthenticator->assert(WebAuthn::toBrowserArray($options))])
            ->assertUnprocessable()->assertJsonValidationErrors('credential');

        $this->postJson(route('account.identities.link'), ['method' => 'oidc', 'provider' => oidcProvider()->slug])->assertForbidden();
        expect(LinkIntent::query()->count())->toBe(0);
    });
});

describe('the log', function () {
    it('logs every link and unlink without the raw sub', function () {
        [$user] = passkeyOnlyAccount();
        $provider = oidcProvider();
        $started = startOidcLink($user, $provider);
        oidcLinkCallback($provider, $started, ['sub' => 'raw-subject-value'])->assertRedirect(route('account'));
        $user->forceFill(['password' => 'a-long-password-1'])->save();
        $identity = $user->identities()->sole();
        $this->withSession(linkProof($user));
        keepSession();
        $this->delete(route('account.identities.destroy', $identity))->assertRedirect()->assertSessionHasNoErrors();

        $entries = AuditEntry::query()->whereIn('action', [AuditAction::IdentityLinked->value, AuditAction::IdentityUnlinked->value])->orderBy('id')->get();
        $expected = ['method' => 'oidc', 'provider' => (int) $provider->id, 'sub_sha256' => substr(hash('sha256', 'raw-subject-value'), 0, 16)];

        expect($entries->pluck('action')->map(fn ($a) => $a instanceof AuditAction ? $a->value : $a)->all())->toBe(['identity.linked', 'identity.unlinked'])
            ->and($entries->pluck('context')->all())->toBe([$expected, $expected])
            ->and($entries->toJson())->not->toContain('raw-subject-value');
    });
});

describe('the page', function () {
    it('lists the ways to sign in and what can still be connected', function () {
        [$user] = passkeyOnlyAccount();
        $home = oidcProvider('home');
        oidcProvider('firm');
        enablePlex();
        linkedToOidc($user, $home, 'listed-sub');

        $this->actingAs($user)->get(route('account'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('ways.password', false)
            ->where('ways.passkeys', 1)
            ->where('ways.only', false)
            ->where('ways.identities.0.method', 'oidc')
            ->where('ways.identities.0.name', 'Home')
            ->missing('ways.identities.0.subject')
            ->where('ways.targets', [['method' => 'oidc', 'provider' => 'firm', 'name' => 'Firm'], ['method' => 'plex', 'provider' => null, 'name' => null]]));
    });

    it('has one row for the passkeys and none for the records of how the account began', function () {
        [$user] = passkeyOnlyAccount();
        linkedToOidc($user, oidcProvider('home'), 'begin-sub');
        foreach (['passkey', 'password'] as $method) {
            Identity::create(['user_id' => $user->id, 'method' => $method, 'provider_key' => 'local', 'subject' => (string) $user->id]);
        }

        $this->actingAs($user)->get(route('account'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('ways.passkeys', 1)
            // The passkey and the OIDC identity count, the two records do not (LoginMethodGuard, unchanged).
            ->where('ways.only', false)
            ->where('ways.identities', fn ($list) => collect($list)->pluck('method')->all() === ['oidc'])
            // The page of the providers' addresses names every entry, the provider by the operator's name.
            ->where('identities', fn ($list) => collect($list)->pluck('name', 'method')->all() === ['oidc' => 'Home', 'passkey' => null, 'password' => null]));
    });

    it('marks an identity that cannot sign in, so that a stale entry can still be disconnected', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        linkedToOidc($user, oidcProvider('live'), 'live-sub');
        $dead = oidcProvider('dead', ['enabled' => false]);
        linkedToOidc($user, $dead, 'dead-sub');

        $this->actingAs($user)->get(route('account'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('ways.only', true)
            ->where('ways.identities', fn ($list) => collect($list)->pluck('usable', 'name')->all() === ['Live' => true, 'Dead' => false]));
    });

    it('says when this is the only way in', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
        linkedToOidc($user, oidcProvider(), 'only-sub');

        $this->actingAs($user)->get(route('account'))->assertOk()->assertInertia(fn ($page) => $page->where('ways.only', true));
    });
});
