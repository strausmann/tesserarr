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
use App\Identity\Plex\PlexPinFlow;
use App\Identity\Plex\PlexSignInFailed;
use App\Invitations\InvitationService;
use App\Mfa\MfaEvidence;
use App\Mfa\MfaPolicy;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Plex\FakePlex;

/*
| The Plex sign-in (task 14, Spec 9.2): a PIN at plex.tv, approved by the
| person, the numeric Plex account id as the subject, the Plex token used
| once and dropped. Against FakePlex: synthetic ids, codes and tokens.
*/

beforeEach(function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    fakePlex();
    enablePlex();
});

it('sends the person to the approval page of plex.tv with a strong pin and a callback from APP_URL', function () {
    $response = $this->post(route('plex.start'));

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://app.plex.tv/auth#?');
    parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
    $query = $fragment['?clientID'] ?? null;
    parse_str(substr($location, strlen('https://app.plex.tv/auth#?')), $query);
    $created = fakePlex()->to('POST', '#^/api/v2/pins$#')[0];
    parse_str((string) $created->getBody(), $form);
    expect($query)->toMatchArray([
        'clientID' => $created->getHeaderLine('X-Plex-Client-Identifier'),
        'forwardUrl' => 'https://tesserarr.example.org/auth/plex/callback',
    ])
        ->and($query['context']['device']['product'])->toBe('Tesserarr')
        ->and($query['code'])->toStartWith('code')
        ->and($form)->toBe(['strong' => 'true'])
        ->and($created->getHeaderLine('X-Plex-Product'))->toBe('Tesserarr')
        ->and($created->getHeaderLine('Accept'))->toBe('application/json')
        ->and($created->getHeaderLine('X-Plex-Token'))->toBe('');
});

it('uses the plex account id as subject, not the username', function () {
    $owner = plexAccount(4711);
    $other = User::factory()->withRole(Roles::USER)->create(['username' => 'plex-person']);

    // The Plex account renamed itself to a name that belongs to another account here: still the owner.
    fakePlex()->account = ['id' => 4711, 'username' => $other->username, 'email' => $other->email];
    plexSignIn()->assertRedirect(route('home'));
    $this->assertAuthenticatedAs($owner);
    $context = SessionAuthContext::of(session()->driver(), $owner);
    expect($context?->method)->toBe(LoginMethod::Plex)->and($context?->providerKey)->toBe('plex');
    auth()->logout();

    // Another Plex account that took the old name: no account here.
    fakePlex()->account = ['id' => 9999, 'username' => $owner->username];
    plexSignIn()->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.no_account')]);
    $this->assertGuest();
});

it('does not persist the plex token', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.json_encode($e->context);
    });
    $user = plexAccount(4711);
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    $response = plexSignIn();
    $response->assertRedirect(route('home'));
    auth()->logout();
    fakePlex()->account = ['id' => 5, 'username' => 'new'];
    plexSignIn(['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));
    // A failed one, too: its reason goes to the log.
    fakePlex()->userStatus = 500;
    plexSignIn()->assertRedirect(route('login'));

    $marker = FakePlex::TOKEN;
    $rows = '';
    foreach (DB::select("select tablename from pg_tables where schemaname = 'public'") as $table) {
        foreach (DB::select('select row_to_json(t)::text as j from "'.$table->tablename.'" t') as $row) {
            $rows .= $row->j."\n";
        }
    }
    expect($rows)->not->toContain($marker)
        ->and(implode("\n", $logged))->not->toContain($marker)
        ->and(json_encode(session()->all()))->not->toContain($marker)
        ->and((string) $response->getContent().json_encode($response->headers->all()))->not->toContain($marker)
        ->and(AuditEntry::query()->get()->toJson())->not->toContain($marker)
        ->and($logged)->not->toBe([])
        ->and($user->fresh())->not->toBeNull();
});

it('does not keep the pin code once the sign-in is done', function () {
    plexAccount(4711);
    plexSignIn()->assertRedirect(route('home'));

    expect(session()->has('plex.pin'))->toBeFalse();
});

describe('the lifetime of a pin', function () {
    it('expires a pin after the plex-reported lifetime', function () {
        plexAccount(4711);
        fakePlex()->expiresIn = 120;
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $this->travel(121)->seconds();

        $asked = count(fakePlex()->requests);
        $this->get(route('plex.callback'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);

        $this->assertGuest();
        // Refused without asking plex.tv.
        expect(count(fakePlex()->requests))->toBe($asked);
    });

    it('still accepts a pin one second before its end', function () {
        plexAccount(4711);
        fakePlex()->expiresIn = 120;
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $this->travel(119)->seconds();

        $this->get(route('plex.callback'))->assertRedirect(route('home'));
    });

    it('takes the earlier of expiresIn and expiresAt', function () {
        plexAccount(4711);
        fakePlex()->expiresIn = 1800;
        fakePlex()->expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $this->travel(61)->seconds();

        $this->get(route('plex.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('never lets a pin live longer than an hour, whatever plex.tv reports', function () {
        plexAccount(4711);
        fakePlex()->expiresIn = 86400;
        fakePlex()->expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $this->travel(PlexPinFlow::MAX_LIFETIME + 1)->seconds();

        $this->get(route('plex.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('refuses an answer without a usable lifetime', function () {
        fakePlex()->expiresIn = 0;

        $this->post(route('plex.start'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
        expect(session()->has('plex.pin'))->toBeFalse();
    });
});

it('throttles pin starts per address', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->post(route('plex.start'))->assertRedirect();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->post(route('plex.start'))->assertTooManyRequests();
    // Every start that got through made a PIN at plex.tv, the refused one none.
    expect(fakePlex()->to('POST', '#^/api/v2/pins$#'))->toHaveCount(10);
    // Another address is not held up by it.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])->post(route('plex.start'))->assertRedirect();
});

it('answers 404 on both routes while Plex is switched off', function () {
    app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test'));

    $this->post(route('plex.start'))->assertNotFound();
    $this->get(route('plex.callback'))->assertNotFound();
    expect(fakePlex()->requests)->toBe([]);
});

it('is off until the operator switches it on', function () {
    app(Settings::class)->set('login.plex.enabled', null, Actor::cli('test'));
    DB::table('app_settings')->where('key', 'login.plex.enabled')->delete();

    $this->post(route('plex.start'))->assertNotFound();
});

describe('the callback', function () {
    it('refuses a callback of a browser that started no pin', function () {
        $this->get(route('plex.callback'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);

        expect(fakePlex()->requests)->toBe([]);
    });

    it('waits for the approval and signs in once the person gave it, with the same pin', function () {
        $user = plexAccount(4711);
        $this->post(route('plex.start'))->assertRedirect();

        $this->get(route('plex.callback'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
        $this->assertGuest();

        fakePlex()->approve();
        $this->get(route('plex.callback'))->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
    });

    it('uses a pin once', function () {
        plexAccount(4711);
        plexSignIn()->assertRedirect(route('home'));
        auth()->logout();

        $this->get(route('plex.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('lets one of two parallel callbacks use an approval', function () {
        plexAccount(4711);
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $pin = session('plex.pin');

        expect(app(PlexPinFlow::class)->poll($pin['id']))->not->toBeNull();
        // The second request read the same pin before the first saved the session.
        session(['plex.pin' => $pin]);
        expect(fn () => app(PlexPinFlow::class)->poll($pin['id']))->toThrow(PlexSignInFailed::class);
        expect(session('plex.pin'))->toBeNull();
    });

    it('does not take a pin of another browser', function () {
        plexAccount(4711);
        $this->post(route('plex.start'))->assertRedirect();
        fakePlex()->approve();
        $pin = session('plex.pin');

        // A second browser has no pin of its own; the id of the first one is no pin to it.
        $this->flushSession();
        expect(fn () => app(PlexPinFlow::class)->poll($pin['id']))->toThrow(PlexSignInFailed::class);
        expect(fakePlex()->to('GET', '#^/api/v2/pins/#'))->toBe([]);
    });

    it('does not take another pin id than the one the browser started', function () {
        $this->post(route('plex.start'))->assertRedirect();
        $pin = session('plex.pin');

        expect(fn () => app(PlexPinFlow::class)->poll($pin['id'] + 1))->toThrow(PlexSignInFailed::class);
        expect(session()->has('plex.pin'))->toBeFalse();
    });

    it('says there is no account yet, and points to an invitation', function () {
        plexSignIn()->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.no_account')]);

        $this->assertGuest();
        expect(Identity::query()->count())->toBe(0);
    });

    it('refuses a locked account', function () {
        plexAccount(4711)->forceFill(['locked_at' => now()])->save();

        plexSignIn()->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
        $this->assertGuest();
    });

    it('answers 501 for the link intent of task 16', function () {
        $this->post(route('plex.start'))->assertRedirect();
        session(['plex.pin' => [...session('plex.pin'), 'intent' => 'link']]);

        $this->get(route('plex.callback'))->assertStatus(501);
    });
});

describe('plex.tv does not answer as expected', function () {
    it('refuses when plex.tv cannot be reached', function () {
        fakePlex()->unreachable = true;

        $this->post(route('plex.start'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
    });

    it('refuses when plex.tv answers the pin with an error', function () {
        fakePlex()->pinsStatus = 500;

        $this->post(route('plex.start'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
    });

    it('refuses a token plex.tv does not accept', function () {
        plexAccount(4711);
        fakePlex()->userStatus = 401;

        plexSignIn()->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
        $this->assertGuest();
    });

    it('refuses an answer without a numeric account id', function (mixed $id) {
        plexAccount(4711);
        fakePlex()->account = ['id' => $id, 'username' => 'x'];

        plexSignIn()->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('plex.failed')]);
        $this->assertGuest();
    })->with([['4711'], [0], [-1], [null], [4711.5], [['4711']]]);

    it('refuses an answer that is not JSON', function () {
        fakePlex()->userBody = '<html>maintenance</html>';
        plexAccount(4711);

        plexSignIn()->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('uses up the pin although the account question failed', function () {
        fakePlex()->userStatus = 500;
        plexSignIn();

        expect(session()->has('plex.pin'))->toBeFalse();
    });
});

describe('redeeming an invitation', function () {
    it('makes the account of the invitation with the plex identity', function () {
        $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
        fakePlex()->account = ['id' => 777, 'username' => 'kim', 'email' => 'kim@example.invalid'];

        plexSignIn(['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));

        $user = auth()->user();
        $identity = Identity::query()->where('method', 'plex')->where('subject', '777')->first();
        expect($user)->toBeInstanceOf(User::class)
            ->and($identity?->user_id)->toBe($user->id)
            ->and($identity?->provider_key)->toBe('plex');
    });

    it('sends a used invitation back to the invitation page', function () {
        $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
        plexSignIn(['intent' => 'redeem', 'token' => $token])->assertRedirect(route('home'));
        auth()->logout();
        fakePlex()->account = ['id' => 778, 'username' => 'second'];

        plexSignIn(['intent' => 'redeem', 'token' => $token])->assertRedirect(route('invite.show'))->assertSessionHasErrors('token');
        $this->assertGuest();
    });

    it('refuses a locked account that redeems an invitation with its identity', function () {
        plexAccount(4711)->forceFill(['locked_at' => now()])->save();
        $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

        plexSignIn(['intent' => 'redeem', 'token' => $token])
            ->assertRedirect(route('invite.show'))->assertSessionHasErrors(['token' => __('plex.failed')]);

        $this->assertGuest();
        expect(AuditEntry::query()->where('action', AuditAction::InvitationRedeemed->value)->exists())->toBeFalse();
    });

    it('needs the token when it redeems', function () {
        $this->post(route('plex.start'), ['intent' => 'redeem'])->assertSessionHasErrors('token');

        expect(fakePlex()->requests)->toBe([]);
    });

    it('does not know other intents', function () {
        $this->post(route('plex.start'), ['intent' => 'link'])->assertSessionHasErrors('intent');
    });
});

describe('the second factor after a Plex sign-in', function () {
    it('asks for the own factor by default and trusts Plex only when the operator says so', function () {
        $user = User::factory()->withTwoFactor()->create();
        $context = SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::NotProven, 'plex');

        expect(app(MfaPolicy::class)->isSatisfied($user, $context))->toBeFalse();

        app(Settings::class)->set('login.plex.mfa_trust', 'trust', Actor::cli('test'));
        expect(app(MfaPolicy::class)->isSatisfied($user, $context))->toBeTrue();
    });

    it('sends an administrator to the second factor even when Plex is trusted', function () {
        app(Settings::class)->set('login.plex.mfa_trust', 'trust', Actor::cli('test'));
        plexAccount(4242, User::factory()->operator()->withTwoFactor()->create());
        fakePlex()->account = ['id' => 4242, 'username' => 'someone'];

        plexSignIn()->assertRedirect(route('home'));

        $this->get(route('dashboard'))->assertRedirect(route('mfa.challenge'));
    });

    it('lets an ordinary account through on a trusted Plex sign-in', function () {
        app(Settings::class)->set('login.plex.mfa_trust', 'trust', Actor::cli('test'));
        plexAccount(4242, User::factory()->withRole(Roles::USER)->withTwoFactor()->create());
        fakePlex()->account = ['id' => 4242, 'username' => 'someone'];

        plexSignIn()->assertRedirect(route('home'));

        $this->get(route('account'))->assertOk();
    });

    it('never counts "trust if proven" for Plex, which sends nothing to prove it with', function () {
        $user = User::factory()->withRole(Roles::USER)->withTwoFactor()->create();
        app(Settings::class)->set('login.plex.mfa_trust', 'trust_if_proven', Actor::cli('test'));
        $context = SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::Proven, 'plex');

        expect(app(MfaPolicy::class)->isSatisfied($user, $context))->toBeFalse();
    });
});

it('offers the button on the sign-in and invitation pages only while Plex is on', function () {
    config(['app.url' => 'http://localhost']);
    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('plex', true));
    $this->get(route('invite.show'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('plex', true));

    app(Settings::class)->set('login.plex.enabled', false, Actor::cli('test'));

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('plex', false));
    $this->get(route('invite.show'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('plex', false));
});
