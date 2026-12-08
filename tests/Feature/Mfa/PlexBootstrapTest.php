<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\PlexBootstrapMail;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaEvidence;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/*
| Operator ruling 08.12.2026 (task 14): an account that uses only Plex (no
| password, no second factor) sets up its first factor with a fresh Plex
| approval, once, measured from the moment this server saw the approval. Not
| for the link intent, not through an identity that waits for the own factor,
| not as an OIDC proof, and the holder is told.
*/

beforeEach(function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    fakePlex();
    enablePlex();
});

/** An account without a password and without a factor, with the Plex identity 4711. */
function plexOnlyAccount(bool $operator = false): User
{
    $user = User::factory()->withRole($operator ? Roles::OPERATOR : Roles::USER)->withConfirmedEmail()->create(['password' => null]);

    return plexAccount(4711, $user);
}

it('lets a plex-only account set up its first factor through the real routes, once', function () {
    Mail::fake();
    $user = plexOnlyAccount();

    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();

    // Written after regenerate(): through the real routes the marker verifies.
    $this->getJson('/confirmation/setup_totp')->assertOk()->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk()->assertJson(['kind' => 'upstream_bootstrap']);
    $this->postJson(route('two-factor.enable'))->assertOk();

    // Used up.
    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();

    // The holder hears of it, and the log records it, without any Plex data.
    // The mail is sent when the proof is issued, not when the factor is active: it says "released".
    Mail::assertQueued(PlexBootstrapMail::class, fn (PlexBootstrapMail $m) => $m->hasTo($user->email) && $m->assertSeeInText('was released for your account') === $m);
    $entry = AuditEntry::query()->where('action', AuditAction::MfaBootstrapPlex->value)->sole();
    expect(json_encode($entry->context))->not->toContain('4711');
});

it('measures from the moment the server saw the approval, for five minutes', function () {
    plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();

    $this->travel(4)->minutes();
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);

    $this->travel(2)->minutes();
    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('writes no marker when the approval came more than ten minutes after the start', function () {
    plexOnlyAccount();
    $this->post(route('plex.start'))->assertRedirect();
    $this->travel(11)->minutes();
    fakePlex()->approve();

    $this->get(route('plex.callback'))->assertRedirect(route('home'));
    keepSessionId();

    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
});

it('counts from the observation, not from the start of a pin that waited', function () {
    plexOnlyAccount();
    $this->post(route('plex.start'))->assertRedirect();
    $this->travel(9)->minutes();
    fakePlex()->approve();
    $this->get(route('plex.callback'))->assertRedirect(route('home'));
    keepSessionId();

    // Nine minutes after the start, but just observed: still fresh.
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
});

it('is no proof in another session', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    $marker = session('mfa.upstream_bootstrap');
    expect($marker)->toBeArray();

    session()->setId(str_repeat('b', 40));
    session()->put('mfa.upstream_bootstrap', $marker);

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeFalse();
});

it('offers no plex proof to an account with a password, with a factor or for another action', function () {
    $user = plexOnlyAccount();
    $user->forceFill(['password' => bcrypt('a-long-synthetic-password')])->save();
    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['password_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
    auth()->logout();

    $user->forceFill(['password' => null])->save();
    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();
    $this->postJson('/confirmation/'.SecurityAction::IssueToken->value.'/upstream')->assertForbidden();
    withConfirmedTotp(auth()->user());
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('offers no plex proof through an identity that waits for the own factor', function () {
    $user = plexOnlyAccount();
    Identity::query()->where('user_id', $user->id)->update(['requires_own_factor' => true]);

    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();

    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('offers no plex proof while a pending identity waits for the own factor', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    $identity = Identity::query()->where('user_id', $user->id)->sole();
    SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::NotProven, 'plex', (int) $identity->id)->store(session()->driver());

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeFalse();
});

it('does not take a plex marker for an oidc one, or the other way round', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    $session = session()->driver();
    $marker = $session->get('mfa.upstream_bootstrap');

    // The kind is part of the seal: a Plex marker relabelled as OIDC does not verify.
    $session->put('mfa.upstream_bootstrap', [...$marker, 'kind' => UpstreamBootstrap::KIND_OIDC]);
    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeFalse();

    // An OIDC marker (a fresh auth_time) in a Plex session: the sign-in method differs.
    $session->forget('mfa.upstream_bootstrap');
    app(UpstreamBootstrap::class)->remember($session, $user, 'plex', time(), 300);
    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeFalse();
});

it('does not take a plex marker in a session of another sign-in method', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    $session = session()->driver();
    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeTrue();

    // Same provider key, another method: only the method check tells them apart.
    SessionAuthContext::upstream($user, LoginMethod::Oidc, MfaEvidence::NotProven, 'plex')->store($session);

    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeFalse();
});

it('lets one of two parallel requests use the marker', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    $session = session()->driver();
    $marker = $session->get('mfa.upstream_bootstrap');

    expect(app(UpstreamBootstrap::class)->consume($session, $user))->toBeTrue();
    // The second request read the same marker before the first saved the session.
    $session->put('mfa.upstream_bootstrap', $marker);
    expect(app(UpstreamBootstrap::class)->consume($session, $user))->toBeFalse();
});

it('writes no marker for the link intent', function () {
    plexOnlyAccount();
    $this->post(route('plex.start'))->assertRedirect();
    session(['plex.pin' => [...session('plex.pin'), 'intent' => 'link']]);
    fakePlex()->approve();

    $this->get(route('plex.callback'))->assertStatus(501);

    expect(session('mfa.upstream_bootstrap'))->toBeNull();
});

it('lets an operator who redeems a recovery invitation with plex set up the first factor', function () {
    $operator = User::factory()->operator()->create(['password' => null]);
    $token = app(InvitationService::class)->issue(Actor::cli('test'), InvitationKind::Recovery, $operator)->plainToken;
    fakePlex()->account = ['id' => 4712, 'username' => 'op', 'email' => 'op@example.invalid'];

    plexSignIn(['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));
    keepSessionId();

    $this->get(route('dashboard'))->assertRedirect(route('mfa.enroll'));
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk();
    $this->postJson(route('two-factor.enable'))->assertOk();
});

it('lets a plain plex account set up the first factor when a second factor is required for everybody', function () {
    app(Settings::class)->set('mfa.required', true, Actor::cli('test'));
    plexOnlyAccount();

    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();

    $this->get(route('account'))->assertRedirect(route('mfa.enroll'));
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk();
});

it('lets an account that lost its factor set it up again through its invited identity', function () {
    $user = plexOnlyAccount();
    withConfirmedTotp($user);
    $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();

    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
});

it('keeps the proof out of reach for a locked account', function () {
    $user = plexOnlyAccount();
    plexSignIn()->assertRedirect(route('home'));
    keepSessionId();
    $user->forceFill(['locked_at' => CarbonImmutable::now()])->save();

    expect(app(ConfirmationProofs::class)->kindsFor($user->fresh(), SecurityAction::SetupTotp, session()->driver()))->toBe([]);
});
