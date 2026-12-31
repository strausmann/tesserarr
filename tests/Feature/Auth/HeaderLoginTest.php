<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\Header\HeaderAuthConfig;
use App\Identity\Header\HeaderAuthMisconfigured;
use App\Identity\Header\HeaderPresets;
use App\Identity\Header\HeaderSignInFailed;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

/*
| The sign-in behind a forward-auth proxy (task 15, Spec 9.2). Trust is the
| DIRECT peer (REMOTE_ADDR, never X-Forwarded-For) plus the shared secret;
| only then is an identity header read. Roles are never read (Spec 9.4).
*/

beforeEach(function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    enableHeaderAuth();
});

it('signs a known identity in and records how it signed in', function () {
    $user = headerAccount('portal-user-1');

    headerEntry()->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    $context = SessionAuthContext::of(session()->driver(), $user);
    expect($context?->method)->toBe(LoginMethod::Header)->and($context?->providerKey)->toBe('header');
    expect($context?->identityId)->toBe((int) $user->identities()->where('method', 'header')->value('id'));
});

describe('who may speak for the portal', function () {
    it('ignores identity headers when REMOTE_ADDR is not a header-auth proxy even if X-Forwarded-For claims one', function () {
        // TESSERARR_TRUSTED_PROXIES=*: $request->ip() is whatever X-Forwarded-For says.
        trustAllForwardedFor();
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Forwarded-For' => '192.0.2.5'], ['REMOTE_ADDR' => '203.0.113.9'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['header' => __('header.failed')]));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::UNTRUSTED_PEER]);
    });

    it('accepts a request from the proxy whose client address differs', function () {
        trustAllForwardedFor();
        $user = headerAccount('portal-user-1');

        // The proxy is 192.0.2.2; the person behind it is 198.51.100.7, and ip() says so.
        headerEntry(['X-Forwarded-For' => '198.51.100.7'], ['REMOTE_ADDR' => '192.0.2.2'])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    });

    it('ignores identity headers without the shared secret', function () {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Tesserarr-Header-Auth' => null])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['header' => __('header.failed')]));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::MISSING_SECRET]);
    });

    it('ignores identity headers with an empty shared secret', function () {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Tesserarr-Header-Auth' => '']));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::MISSING_SECRET]);
    });

    it('ignores identity headers with a wrong shared secret, however close', function (string $secret) {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Tesserarr-Header-Auth' => $secret]));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::BAD_SECRET]);
    })->with([
        'a prefix' => [substr(HEADER_TEST_SECRET, 0, 20)],
        'one character more' => [HEADER_TEST_SECRET.'x'],
        'other case' => [strtoupper(HEADER_TEST_SECRET)],
    ]);

    it('refuses a shared secret that came joined with another value', function () {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET.', other']));

        expect($reasons)->toBe([HeaderSignInFailed::BAD_SECRET]);
        $this->assertGuest();
    });

    it('reads the shared secret from the header the operator named', function () {
        enableHeaderAuth(['secret_header' => 'X-Portal-Guard']);
        $user = headerAccount('portal-user-1');

        headerEntry(['X-Tesserarr-Header-Auth' => null, 'X-Portal-Guard' => HEADER_TEST_SECRET])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    });

    it('does not read a single identity header from a request that failed the trust check', function () {
        // A request from a stranger must not even get as far as the lookup: no query on identities.
        headerAccount('portal-user-1');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        headerEntry(['X-Tesserarr-Header-Auth' => null]);

        expect(array_filter($queries, fn (string $sql) => str_contains($sql, '"identities"')))->toBe([]);
    });

    it('refuses every request while no shared secret is set, however well it is formed', function () {
        enableHeaderAuth(['secret' => '']);
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['X-Tesserarr-Header-Auth' => '']));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::NOT_CONFIGURED]);
    });

    it('answers 404 while the operator has the method switched off', function () {
        app(Settings::class)->set('login.header.enabled', false, Actor::cli('test'));
        headerAccount('portal-user-1');

        headerEntry()->assertNotFound();
        $this->assertGuest();
    });

    it('answers 404 until the operator switched the method on', function () {
        app(Settings::class)->set('login.header.enabled', null, Actor::cli('test'));

        headerEntry()->assertNotFound();
    });

    it('reads the headers at the entry only, never on another route', function () {
        $user = headerAccount('portal-user-1');
        headerAccount('portal-user-2');
        headerEntry()->assertRedirect(route('home'));

        // Later requests of the session carry other headers, even perfect ones: the session counts.
        $this->withHeaders(['X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET, 'Remote-User-Id' => 'portal-user-2'])
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
            ->get('/account')
            ->assertOk();
        $this->assertAuthenticatedAs($user);
    });

    it('does not sign anybody in on a route other than the entry, whatever the headers say', function () {
        headerAccount('portal-user-1');

        $this->withHeaders(['X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET, 'Remote-User-Id' => 'portal-user-1'])
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
            ->get('/dashboard')
            ->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('throttles the entry per address', function () {
        headerAccount('portal-user-1');

        foreach (range(1, 30) as $_) {
            headerEntry(['X-Tesserarr-Header-Auth' => null])->assertRedirect(route('login'));
        }

        headerEntry(['X-Tesserarr-Header-Auth' => null])->assertTooManyRequests();
    });
});

describe('the subject', function () {
    it('rejects an empty subject header', function (?string $subject) {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => headerEntry(['Remote-User-Id' => $subject])->assertRedirect(route('login')));

        $this->assertGuest();
        expect($reasons)->toHaveCount(1)->and($reasons[0])->toBeIn([HeaderSignInFailed::BAD_SUBJECT, HeaderSignInFailed::MISSING_SUBJECT]);
    })->with([
        'empty' => [''],
        'spaces' => ['   '],
        'missing' => [null],
    ]);

    it('names the reason: missing, or empty', function () {
        expect(headerRefusals(fn () => headerEntry(['Remote-User-Id' => null])))->toBe([HeaderSignInFailed::MISSING_SUBJECT])
            ->and(headerRefusals(fn () => headerEntry(['Remote-User-Id' => ''])))->toBe([HeaderSignInFailed::BAD_SUBJECT]);
    });

    it('rejects a subject that is too long or carries control characters', function (string $subject) {
        $reasons = headerRefusals(fn () => headerEntry(['Remote-User-Id' => $subject]));

        expect($reasons)->toBe([HeaderSignInFailed::BAD_SUBJECT]);
        $this->assertGuest();
    })->with([
        'too long' => [str_repeat('a', 256)],
        'control character' => ["alice\x07"],
        'bad encoding' => ["alice\xC3\x28"],
    ]);

    it('does not take a subject sent twice, as a list or joined the way FrankenPHP joins repeated lines', function (callable $send) {
        headerAccount('portal-user-1');

        $reasons = headerRefusals(fn () => $send());

        expect($reasons)->toBe([HeaderSignInFailed::BAD_SUBJECT]);
        $this->assertGuest();
    })->with([
        // The request builder cannot send two values in one header; a hand-made header bag can (other SAPIs keep them apart).
        'as a list' => [function () {
            $request = Request::create(route('header.enter'), 'GET', server: ['REMOTE_ADDR' => '192.0.2.2']);
            $request->headers->set('X-Tesserarr-Header-Auth', HEADER_TEST_SECRET);
            $request->headers->set('Remote-User-Id', ['portal-user-1', 'portal-user-2']);

            return app(Kernel::class)->handle($request);
        }],
        // FrankenPHP puts repeated header lines into one variable, joined with ", ": PHP never sees two values there.
        'joined with a comma' => [fn () => headerEntry(['Remote-User-Id' => 'portal-user-1, portal-user-2'])],
        'joined without a space' => [fn () => headerEntry(['Remote-User-Id' => 'portal-user-1,portal-user-2'])],
    ]);

    it('drops an address that came joined, and keeps the one it has', function () {
        $user = headerAccount('portal-user-1');

        headerEntry(['Remote-Email' => 'a@portal.example.org, b@portal.example.org'])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        expect(Identity::query()->where('user_id', $user->id)->sole()->email)->toBeNull();
    });

    it('does not let a changed portal re-map an old subject onto another person', function () {
        // Alice was invited under Pangolin's id header; her subject is "7".
        $alice = headerAccount('7');

        // The operator switches to Authelia, whose user NAME header now carries "7" for somebody else.
        enableHeaderAuth(['preset' => 'authelia', 'headers' => ['subject' => 'Remote-User']]);
        $reasons = headerRefusals(fn () => headerEntry(['Remote-User-Id' => null, 'Remote-User' => '7'])->assertRedirect(route('login')));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::NO_ACCOUNT]);

        // Back at the first source she signs in as before; the namespace is the header, not the preset.
        enableHeaderAuth();
        headerEntry(['Remote-User-Id' => '7'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($alice);
    });

    it('refuses an identity stored under the bare provider key, and says there is no account', function () {
        // The key before identities were namespaced by their source (`header:<subject header>`).
        $user = User::factory()->withRole(Roles::USER)->create();
        app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Header, 'header', 'portal-user-1'), AttachReason::Invited);

        $reasons = headerRefusals(fn () => headerEntry()
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['header' => __('header.no_account')]));

        expect($reasons)->toBe([HeaderSignInFailed::NO_ACCOUNT]);
        $this->assertGuest();
    });

    it('treats the same subject under a changed subject header as another identity', function () {
        headerAccount('7');
        enableHeaderAuth(['headers' => ['subject' => 'X-Other-Id']]);

        $reasons = headerRefusals(fn () => headerEntry(['X-Other-Id' => '7'])->assertRedirect(route('login')));

        expect($reasons)->toBe([HeaderSignInFailed::NO_ACCOUNT]);
        $this->assertGuest();
    });

    it('takes the subject as sent: another spelling is another identity', function () {
        headerAccount('Portal-User-1');

        headerEntry(['Remote-User-Id' => 'portal-user-1'])->assertRedirect(route('login'));

        $this->assertGuest();
    });

    it('takes the subject from the header of the preset, or the one the operator named', function () {
        enableHeaderAuth(['preset' => 'authentik']);
        $user = headerAccount('uid-77', source: 'x-authentik-uid');

        headerEntry(['Remote-User-Id' => 'portal-user-1', 'X-authentik-uid' => 'uid-77'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        enableHeaderAuth(['preset' => 'authentik', 'headers' => ['subject' => 'X-Custom-Subject']]);
        $second = headerAccount('custom-1', source: 'x-custom-subject');
        headerEntry(['X-authentik-uid' => 'uid-77', 'X-Custom-Subject' => 'custom-1'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($second);
    });
});

describe('accounts', function () {
    it('says there is no account yet, and points to an invitation', function () {
        $reasons = headerRefusals(fn () => headerEntry()
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['header' => __('header.no_account')]));

        $this->assertGuest();
        expect($reasons)->toBe([HeaderSignInFailed::NO_ACCOUNT])->and(Identity::query()->count())->toBe(0);
    });

    it('refuses a locked account', function () {
        headerAccount('portal-user-1')->forceFill(['locked_at' => now()])->save();

        $reasons = headerRefusals(fn () => headerEntry()->assertRedirect(route('login'))->assertSessionHasErrors(['header' => __('header.failed')]));

        expect($reasons)->toBe([HeaderSignInFailed::LOCKED]);
        $this->assertGuest();
    });

    it('never reads the role header', function () {
        $user = headerAccount('portal-user-1');

        // Every name a portal uses for roles or groups, with the highest value there is.
        headerEntry(['Remote-Role' => 'operator', 'Remote-Groups' => 'admins,operator', 'X-authentik-groups' => 'operator', 'X-Auth-Request-Groups' => 'operator'])
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        expect($user->fresh()->getRoleNames()->all())->toBe([Roles::USER])
            ->and(array_intersect(array_map(fn (Permission $p) => $p->value, Permission::administrative()), array_map(fn (Permission $p) => $p->value, $user->fresh()->grantedPermissions())))->toBe([]);
    });

    it('names no role header in any preset', function () {
        foreach (HeaderPresets::all() as $preset) {
            foreach ([$preset->subject, $preset->name, $preset->email] as $header) {
                expect(strtolower((string) $header))->not->toContain('role')->not->toContain('group');
            }
        }
    });

    it('updates the display name and the identity email on every sign-in but never the account email', function () {
        $user = User::factory()->withRole(Roles::USER)->withConfirmedEmail('own@example.org')->create(['display_name' => 'Old Name']);
        headerAccount('portal-user-1', $user);
        $accountEmail = DB::table('users')->where('id', $user->id)->value('email');

        headerEntry(['Remote-Name' => 'First Name', 'Remote-Email' => 'first@portal.example.org'])->assertRedirect(route('home'));
        $identity = Identity::query()->where('subject', 'portal-user-1')->firstOrFail();
        expect($user->fresh()->display_name)->toBe('First Name')->and($identity->email)->toBe('first@portal.example.org');
        auth()->logout();

        // Every sign-in, not only the first: the portal wins for the name.
        headerEntry(['Remote-Name' => 'Second Name', 'Remote-Email' => 'second@portal.example.org'])->assertRedirect(route('home'));
        expect($user->fresh()->display_name)->toBe('Second Name')
            ->and($identity->fresh()->email)->toBe('second@portal.example.org')
            ->and(DB::table('users')->where('id', $user->id)->value('email'))->toBe($accountEmail)
            ->and($user->fresh()->confirmedEmail())->toBe('own@example.org');
    });

    it('keeps what it has when the portal sends nothing usable', function () {
        $user = User::factory()->withRole(Roles::USER)->create(['display_name' => 'Kept Name']);
        headerAccount('portal-user-1', $user);
        Identity::query()->where('subject', 'portal-user-1')->firstOrFail()->forceFill(['email' => 'kept@portal.example.org'])->save();

        headerEntry(['Remote-Name' => "Evil\x1b[31mName", 'Remote-Email' => 'not an address'])->assertRedirect(route('home'));

        expect($user->fresh()->display_name)->toBe('Kept Name')
            ->and(Identity::query()->where('subject', 'portal-user-1')->firstOrFail()->email)->toBe('kept@portal.example.org');
    });

    it('works without name and address headers at all', function () {
        $user = headerAccount('portal-user-1');

        headerEntry(['Remote-Name' => null, 'Remote-Email' => null])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    });

    it('does not put the portal address in the account address column', function () {
        $user = headerAccount('portal-user-1');

        headerEntry(['Remote-Email' => 'someone@portal.example.org'])->assertRedirect(route('home'));

        expect(DB::table('users')->where('id', $user->id)->value('email'))->toBeNull();
    });
});

describe('invitations', function () {
    it('redeems an invitation token on first header sign-in in one transaction', function () {
        $issued = app(InvitationService::class)->issue(Actor::cli('test'));

        $this->post(route('header.invitation'), ['token' => $issued->plainToken])->assertRedirect(route('header.enter'));
        headerEntry(['Remote-Name' => 'New Person'])->assertRedirect(route('home'));

        $user = User::query()->where('display_name', 'New Person')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $invitation = Invitation::query()->findOrFail($issued->invitation->getKey());
        // The invitation is used up by exactly this account, with this identity.
        expect($invitation->redeemed_by_user_id)->toBe($user->id)
            ->and(Identity::query()->where('user_id', $user->id)->pluck('method', 'subject')->all())->toBe(['portal-user-1' => 'header'])
            ->and($user->getRoleNames()->all())->toBe([Roles::USER])
            ->and(session()->has('header.invitation'))->toBeFalse();
    });

    it('does not take the token in a URL', function () {
        $issued = app(InvitationService::class)->issue(Actor::cli('test'));

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->withHeaders(['X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET, 'Remote-User-Id' => 'x'])
            ->get(route('header.enter', ['token' => $issued->plainToken, 'invitation' => $issued->plainToken]))->assertRedirect(route('login'));

        $this->assertGuest();
        expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_by_user_id)->toBeNull();
    });

    it('does not use the invitation when the account is locked, so the redemption is not recorded', function () {
        $issued = app(InvitationService::class)->issue(Actor::cli('test'));
        headerAccount('portal-user-1')->forceFill(['locked_at' => now()])->save();

        $this->post(route('header.invitation'), ['token' => $issued->plainToken]);
        headerEntry()->assertRedirect(route('invite.show'));

        $this->assertGuest();
        // Refused inside the transaction: the redemption is not recorded either.
        expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_by_user_id)->toBeNull()
            ->and(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_at)->toBeNull()
            ->and(AuditEntry::query()->where('action', AuditAction::InvitationRedeemed->value)->exists())->toBeFalse();
    });

    it('holds a handed-over token for ten minutes and uses it once', function () {
        $issued = app(InvitationService::class)->issue(Actor::cli('test'));
        $this->post(route('header.invitation'), ['token' => $issued->plainToken]);

        $this->travel(11)->minutes();
        // Too old: an ordinary sign-in, and there is no account for it.
        headerEntry()->assertRedirect(route('login'))->assertSessionHasErrors(['header' => __('header.no_account')]);

        $this->post(route('header.invitation'), ['token' => $issued->plainToken]);
        headerEntry()->assertRedirect(route('home'));
        auth()->logout();
        // Once: a second entry finds the account, it does not redeem again.
        headerEntry()->assertRedirect(route('home'));
        expect(Identity::query()->count())->toBe(1);
    });

    it('refuses a token that is no token without keeping it', function () {
        $this->post(route('header.invitation'), ['token' => 'not-a-token'])->assertRedirect(route('invite.show'))->assertSessionHasErrors('token');

        expect(session()->has('header.invitation'))->toBeFalse();
    });

    it('refuses to take a token while the method is off', function () {
        app(Settings::class)->set('login.header.enabled', false, Actor::cli('test'));

        $this->post(route('header.invitation'), ['token' => str_repeat('a', 43)])->assertNotFound();
    });

    it('redeems for an existing account when the identity is already its own and leaves the invitation unused', function () {
        $user = headerAccount('portal-user-1');
        $issued = app(InvitationService::class)->issue(Actor::cli('test'));

        $this->post(route('header.invitation'), ['token' => $issued->plainToken]);
        headerEntry()->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_by_user_id)->toBeNull();
    });
});

describe('the second factor', function () {
    it('sends an administrator to the second factor even when the method is trusted', function () {
        app(Settings::class)->set('login.header.mfa_trust', 'trust', Actor::cli('test'));
        $operator = headerAccount('portal-user-1', User::factory()->withRole(Roles::OPERATOR)->create());

        headerEntry()->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($operator);

        // The real route, the real middleware: no second factor in this session.
        $this->get('/account')->assertRedirect(route('mfa.enroll'));
    });

    it('lets an ordinary account through when the method is trusted and the operator requires a factor from everybody', function () {
        everybodyNeedsMfa(true);
        app(Settings::class)->set('login.header.mfa_trust', 'trust', Actor::cli('test'));
        headerAccount('portal-user-1');

        headerEntry()->assertRedirect(route('home'));

        $this->get('/account')->assertOk();
    });

    it('asks an ordinary account for its own factor by default when the operator requires one from everybody', function () {
        everybodyNeedsMfa(true);
        headerAccount('portal-user-1');

        headerEntry()->assertRedirect(route('home'));

        $this->get('/account')->assertRedirect(route('mfa.enroll'));
    });
});

describe('the settings of the environment', function () {
    it('refuses a shared secret shorter than 32 bytes, naming the variable and the minimum', function () {
        expect(fn () => HeaderAuthConfig::fromConfig(['secret' => str_repeat('s', 31)]))
            ->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_SECRET must be at least 32 bytes');
        expect(HeaderAuthConfig::fromConfig(['secret' => str_repeat('s', 32)])->configured())->toBeTrue();
    });

    it('refuses a subject header whose namespace would not fit the identity column', function () {
        // `header:` and the name are the provider key, which the column holds up to 64 characters.
        expect(HeaderAuthConfig::fromConfig(['headers' => ['subject' => str_repeat('a', 57)]])->providerKey())->toHaveLength(64);
        expect(fn () => HeaderAuthConfig::fromConfig(['headers' => ['subject' => str_repeat('a', 58)]]))
            ->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_HEADER_SUBJECT');
    });

    it('refuses a shared secret with a comma: a repeated header line would be joined with one', function () {
        expect(fn () => HeaderAuthConfig::fromConfig(['secret' => str_repeat('s', 31).',']))
            ->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_SECRET must not contain a comma');
    });

    it('does not put the secret into the message', function () {
        $secret = 'short-secret-value';

        try {
            HeaderAuthConfig::fromConfig(['secret' => $secret]);
        } catch (HeaderAuthMisconfigured $e) {
            expect($e->getMessage())->not->toContain($secret);
        }
    });

    it('compares the shared secret as text, never as a number', function () {
        // Both read as the number zero ("0e..." is scientific notation): a loose comparison would call them equal.
        $secret = '0e'.str_repeat('1', 40);
        $config = HeaderAuthConfig::fromConfig(['secret' => $secret]);

        expect($config->secretMatches('0e'.str_repeat('2', 40)))->toBeFalse()
            ->and($config->secretMatches('0'))->toBeFalse()
            ->and($config->secretMatches($secret))->toBeTrue();
    });

    it('treats no secret as a method that is not set up', function () {
        expect(HeaderAuthConfig::fromConfig(['secret' => null])->configured())->toBeFalse()
            ->and(HeaderAuthConfig::fromConfig(['secret' => ''])->secretMatches(''))->toBeFalse();
    });

    it('refuses to boot with a header secret shorter than 32 bytes', function (string $secret, bool $boots) {
        // A long-running process of the central instance (the queue worker here) checks it while it boots.
        $result = Process::path(base_path())->timeout(30)->env([
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'TESSERARR_HEADER_AUTH_SECRET' => $secret,
        ])->run([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once', '--stop-when-empty']);

        $output = $result->output().$result->errorOutput();
        if ($boots) {
            expect($result->successful())->toBeTrue($output);

            return;
        }
        expect($result->successful())->toBeFalse()
            ->and($output)->toContain('TESSERARR_HEADER_AUTH_SECRET must be at least 32 bytes')
            ->not->toContain($secret);
    })->with([
        // A control byte: no output of the start holds it by chance, as it would a letter.
        'one byte' => ["\x01", false],
        'thirty-one bytes' => [str_repeat('s', 31), false],
        'thirty-two bytes' => [str_repeat('s', 32), true],
        'not set' => ['', true],
    ]);

    it('refuses a portal without a stable key until the subject header is set on purpose', function (string $preset) {
        // ADR-0010 point 4: these portals send a user name, which can be given to somebody else.
        $config = ['secret' => HEADER_TEST_SECRET, 'preset' => $preset];

        expect(fn () => HeaderAuthConfig::fromConfig($config))
            ->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_HEADER_SUBJECT')
            ->and(fn () => HeaderAuthConfig::fromConfig([...$config, 'headers' => ['subject' => '  ']]))
            ->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_HEADER_SUBJECT');

        // Naming the header, even the preset's own one, is the operator's decision.
        $named = HeaderPresets::find($preset)->subject;
        $setUp = HeaderAuthConfig::fromConfig([...$config, 'headers' => ['subject' => $named]]);
        expect($setUp->configured())->toBeTrue()->and($setUp->subjectHeader)->toBe($named)->and($setUp->subjectIsStable())->toBeFalse();

        // Without a secret the method is off, and nothing stops the start.
        expect(HeaderAuthConfig::fromConfig(['preset' => $preset])->configured())->toBeFalse();
    })->with(['authelia', 'oauth2-proxy', 'traefik-forward-auth']);

    it('needs no subject header for a portal with a stable key', function (string $preset) {
        expect(HeaderAuthConfig::fromConfig(['secret' => HEADER_TEST_SECRET, 'preset' => $preset])->configured())->toBeTrue();
    })->with(['authentik', 'pangolin', 'tinyauth']);

    it('refuses a proxy entry that is no address, and an unknown portal', function () {
        expect(fn () => HeaderAuthConfig::fromConfig(['proxies' => ['192.0.2.0/33']]))->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_PROXIES')
            ->and(fn () => HeaderAuthConfig::fromConfig(['proxies' => ['proxy.example.org']]))->toThrow(HeaderAuthMisconfigured::class)
            ->and(fn () => HeaderAuthConfig::fromConfig(['preset' => 'unknown']))->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_PRESET')
            ->and(fn () => HeaderAuthConfig::fromConfig(['headers' => ['subject' => "Bad Name\n"]]))->toThrow(HeaderAuthMisconfigured::class, 'TESSERARR_HEADER_AUTH_HEADER_SUBJECT');
    });

    it('matches proxies by address and by range, v4 and v6', function () {
        $config = HeaderAuthConfig::fromConfig(['proxies' => ['192.0.2.0/25', '198.51.100.7', '2001:db8::/32']]);

        expect($config->isProxy('192.0.2.100'))->toBeTrue()
            ->and($config->isProxy('192.0.2.200'))->toBeFalse()
            ->and($config->isProxy('198.51.100.7'))->toBeTrue()
            ->and($config->isProxy('198.51.100.8'))->toBeFalse()
            ->and($config->isProxy('2001:db8::5'))->toBeTrue()
            ->and($config->isProxy('2001:db9::5'))->toBeFalse()
            ->and($config->isProxy('not an address'))->toBeFalse()
            ->and(HeaderAuthConfig::fromConfig(['proxies' => []])->isProxy('192.0.2.1'))->toBeFalse();
    });

    it('knows which presets have an immutable subject', function () {
        $stable = fn (string $preset, array $headers = []) => HeaderAuthConfig::fromConfig(['preset' => $preset, 'headers' => $headers])->subjectIsStable();

        expect($stable('pangolin'))->toBeTrue()
            ->and($stable('authentik'))->toBeTrue()
            ->and($stable('tinyauth'))->toBeTrue()
            ->and($stable('authelia'))->toBeFalse()
            ->and($stable('oauth2-proxy'))->toBeFalse()
            ->and($stable('traefik-forward-auth'))->toBeFalse()
            // A header the operator picked is no promise of the portal.
            ->and($stable('pangolin', ['subject' => 'Remote-User']))->toBeFalse();
    });
});

it('logs no subject, address, name or secret of the person', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e->message.json_encode($e->context);
    });

    headerEntry(['Remote-Name' => 'Secret Person Name', 'Remote-Email' => 'secret.person@portal.example.org', 'Remote-User-Id' => 'secret-subject-9'])->assertRedirect(route('login'));
    headerEntry(['X-Tesserarr-Header-Auth' => 'a-wrong-secret-value'], ['REMOTE_ADDR' => '203.0.113.9']);

    $text = implode("\n", $logged);
    expect($text)->toContain('Header sign-in refused')
        ->not->toContain('secret-subject-9')
        ->not->toContain('Secret Person Name')
        ->not->toContain('secret.person@')
        ->not->toContain(HEADER_TEST_SECRET)
        ->not->toContain('a-wrong-secret-value');
});
