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
use App\Mail\HeaderBootstrapMail;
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
| Operator ruling 09.12.2026 (task 15, option B): an account behind a header
| proxy (no password, no second factor) sets up its first factor with a fresh
| header sign-in as the proof, exactly as for Plex: only after a header sign-in
| of THIS session (written after regenerate()), once, five minutes, bound to the
| account and the session, never through an identity that waits for the own
| factor, audited, and the holder is told. A header entry needs no interaction,
| so nothing is used implicitly: the proof exists only once the person presses
| the button of the confirmation dialog (a POST).
*/

beforeEach(function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    enableHeaderAuth();
});

/** An account without a password and without a factor, with the header identity "portal-user-1". */
function headerOnlyAccount(bool $operator = false): User
{
    $user = User::factory()->withRole($operator ? Roles::OPERATOR : Roles::USER)->withConfirmedEmail()->create(['password' => null]);

    return headerAccount('portal-user-1', $user);
}

it('lets a header-only account set up its first factor through the real routes, once', function () {
    Mail::fake();
    $user = headerOnlyAccount();

    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    $this->getJson('/confirmation/setup_totp')->assertOk()->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk()->assertJson(['kind' => 'upstream_bootstrap']);
    $this->postJson(route('two-factor.enable'))->assertOk();

    // Used up.
    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();

    Mail::assertQueued(HeaderBootstrapMail::class, fn (HeaderBootstrapMail $m) => $m->hasTo($user->email) && $m->assertSeeInText('was released for your account') === $m);
    $entry = AuditEntry::query()->where('action', AuditAction::MfaBootstrapHeader->value)->sole();
    expect($entry->context)->toBe(['action' => 'setup_totp'])
        ->and(json_encode($entry->context))->not->toContain('portal-user-1');
});

it('uses nothing implicitly: only the POST of the dialog releases it', function () {
    Mail::fake();
    everybodyNeedsMfa(true);
    headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    // Looking at the enrol page and at the kinds, as often as one likes, uses the marker up for nothing.
    $this->get(route('mfa.enroll'))->assertOk();
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);

    expect(AuditEntry::query()->where('action', AuditAction::MfaBootstrapHeader->value)->count())->toBe(0);
    Mail::assertNothingQueued();
    // A factor cannot be set up without it.
    $this->postJson(route('two-factor.enable'))->assertStatus(403);
});

it('measures five minutes from the header sign-in', function () {
    headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    $this->travel(4)->minutes();
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);

    $this->travel(2)->minutes();
    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('is no proof in another session', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $marker = session('mfa.upstream_bootstrap');
    expect($marker)->toBeArray();

    session()->setId(str_repeat('b', 40));
    session()->put('mfa.upstream_bootstrap', $marker);

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeFalse();
});

it('is no proof for another account', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $other = User::factory()->withRole(Roles::USER)->create(['password' => null]);

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeTrue()
        ->and(app(UpstreamBootstrap::class)->usable(session()->driver(), $other))->toBeFalse();
});

it('offers no header proof to an account with a password, with a factor or for another action', function () {
    $user = headerOnlyAccount();
    $user->forceFill(['password' => bcrypt('a-long-synthetic-password')])->save();
    headerEntry()->assertRedirect(route('home'));
    keepSessionId();
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['password_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
    auth()->logout();

    $user->forceFill(['password' => null])->save();
    headerEntry()->assertRedirect(route('home'));
    keepSessionId();
    $this->postJson('/confirmation/'.SecurityAction::IssueToken->value.'/upstream')->assertForbidden();
    withConfirmedTotp(auth()->user());
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('offers no header proof through an identity that waits for the own factor', function () {
    $user = headerOnlyAccount();
    Identity::query()->where('user_id', $user->id)->update(['requires_own_factor' => true]);

    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    expect($this->getJson('/confirmation/setup_totp')->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('offers no header proof while a pending identity waits for the own factor', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $identity = Identity::query()->where('user_id', $user->id)->sole();
    SessionAuthContext::upstream($user, LoginMethod::Header, MfaEvidence::NotProven, 'header', (int) $identity->id)->store(session()->driver());

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeFalse();
});

it('does not take a header marker in a session of another sign-in method', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $session = session()->driver();
    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeTrue();

    // Same provider key, another method: only the method check tells them apart.
    SessionAuthContext::upstream($user, LoginMethod::Oidc, MfaEvidence::NotProven, 'header')->store($session);

    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeFalse();
});

it('does not take a header marker for a plex one', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $session = session()->driver();
    $marker = $session->get('mfa.upstream_bootstrap');
    // The kind is part of the HMAC: a marker relabelled as a Plex one does not verify.
    $session->put('mfa.upstream_bootstrap', [...$marker, 'kind' => UpstreamBootstrap::KIND_PLEX]);

    expect(app(UpstreamBootstrap::class)->usable($session, $user))->toBeFalse();
});

it('writes no marker when the sign-in did not come through a header identity of this account', function () {
    $user = headerOnlyAccount();
    $other = headerAccount('portal-user-2');
    $identity = Identity::query()->where('user_id', $other->id)->sole();
    $session = session()->driver();

    app(UpstreamBootstrap::class)->rememberHeader($session, $user, $identity);

    expect($session->get('mfa.upstream_bootstrap'))->toBeNull();
});

it('writes no marker for an identity that waits for the own factor', function () {
    $user = headerOnlyAccount();
    $identity = Identity::query()->where('user_id', $user->id)->sole();
    $identity->forceFill(['requires_own_factor' => true])->save();
    $session = session()->driver();

    app(UpstreamBootstrap::class)->rememberHeader($session, $user, $identity);

    expect($session->get('mfa.upstream_bootstrap'))->toBeNull();
});

it('withdraws the offer when the identity starts waiting for the own factor after the sign-in', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeTrue();

    Identity::query()->where('user_id', $user->id)->update(['requires_own_factor' => true]);

    expect(app(UpstreamBootstrap::class)->usable(session()->driver(), $user))->toBeFalse();
});

it('lets one of two parallel requests use the marker', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    $session = session()->driver();
    $copy = $session->get('mfa.upstream_bootstrap');

    expect(app(UpstreamBootstrap::class)->consume($session, $user))->toBeTrue();
    // The second request read the marker before the first saved the session.
    $session->put('mfa.upstream_bootstrap', $copy);

    expect(app(UpstreamBootstrap::class)->consume($session, $user))->toBeFalse();
});

it('writes no marker for the link intent', function () {
    headerOnlyAccount();
    $this->withSession(['header.intent' => 'link']);

    headerEntry()->assertStatus(501);

    $this->assertGuest();
    expect(session('mfa.upstream_bootstrap'))->toBeNull();
});

it('lets a plain account set up the first factor when a second factor is required for everybody', function () {
    Mail::fake();
    everybodyNeedsMfa(true);
    headerOnlyAccount();

    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    $this->get(route('mfa.enroll'))->assertInertia(fn ($page) => $page->where('can_confirm', true)->where('signed_in_via', 'header'));
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk();
});

it('keeps the proof out of reach for a locked account', function () {
    $user = headerOnlyAccount();
    headerEntry()->assertRedirect(route('home'));
    keepSessionId();
    $user->forceFill(['locked_at' => CarbonImmutable::now()])->save();

    expect(app(ConfirmationProofs::class)->kindsFor($user->fresh(), SecurityAction::SetupTotp, session()->driver()))->toBe([]);
});

it('lets an administrative account only enrol a factor with it, and keeps MfaPolicy in force until it has one', function () {
    Mail::fake();
    // Even the operator's own "trust the portal" setting never satisfies the factor of an administrator.
    app(Settings::class)->set('login.header.mfa_trust', 'trust', Actor::cli('test'));
    headerOnlyAccount(true);

    headerEntry()->assertRedirect(route('home'));
    keepSessionId();

    $this->get('/account')->assertRedirect(route('mfa.enroll'));
    $this->getJson('/confirmation/setup_totp')->assertJson(['kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk();
    $this->postJson(route('two-factor.enable'))->assertOk();

    // Enrolled but not confirmed: the factor is not proven in this session, so the block stays.
    $this->get('/account')->assertRedirect(route('mfa.enroll'));
});
