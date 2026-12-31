<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use const Tests\Support\MAIL_DISCOVERY;
use const Tests\Support\MAIL_HOST;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Roles;
use App\Mail\MailAccount;
use App\Mail\MailAccountTokenStore;
use App\Mail\MailSetup;
use App\Mail\Transport\AccountTransport;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Strausmann\JmapClient\Auth\TokenEndpoint;
use Strausmann\JmapClient\Auth\TokenRefresher;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\ReauthRequired;
use Strausmann\JmapClient\Tests\Support as Jmap;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Support\Mail\FlakyTransport;
use Tests\Support\Mail\SmtpSink;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\fakeJmapServer;
use function Tests\Support\fakeMailDns;
use function Tests\Support\mailAccount;
use function Tests\Support\pendingDiscovery;
use function Tests\Support\readyJmapAccount;
use function Tests\Support\readySmtpAccount;

/*
| The mail settings page (task 10a): SMTP, or JMAP found by the sender's
| address and signed in with the mail account (device code, authorization
| code with PKCE, token or app password), the rule for recipients without a
| key, and a test mail. Secrets never reach the page; tokens are stored
| encrypted and renewed one process at a time.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->withConfirmedEmail('operator@example.invalid')->create();
    // A fresh second factor for one change of the mail settings (task 11),
    // given again before each request.
    $this->as = fn (?User $user = null) => $this->actingAs($user ?? $this->operator, 'web')
        ->withSession(confirmedFor($user ?? $this->operator, SecurityAction::MailSettings));
    $this->base = (int) (AuditEntry::query()->max('id') ?? 0);
});

function mailEntries(int $base, AuditAction $action): Collection
{
    // Ordered by id: entries of one second share a timestamp, and a select without an order gives no promise
    // about which of them comes first (the test of the test mail compares the outcomes as a list).
    return AuditEntry::query()->where('id', '>', $base)->where('action', $action->value)->orderBy('id')->get();
}

it('shows the page to an operator without any secret', function () {
    // Made up here, so no scanner takes a literal for a credential.
    $stored = bin2hex(random_bytes(8));
    mailAccount(['transport' => 'smtp', 'smtp_host' => 'smtp.example.org', 'smtp_port' => 587, 'smtp_encryption' => 'starttls', 'smtp_username' => 'tesserarr', 'smtp_password' => $stored]);

    $response = ($this->as)()->get('/settings/mail')->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('admin/settings/Mail')
        ->where('account.transport', 'smtp')
        ->where('account.state', 'ready')
        ->where('account.smtp.host', 'smtp.example.org')
        ->where('account.smtp.password_set', true)
        ->where('policy.without_key', 'send_plain')
        ->where('own_address', true)
        ->where('callback_url', url('admin/mail/oauth/callback')));
    expect($response->getContent())->not->toContain($stored);
});

it('says when MAIL_MAILER sends the mail instead of the account on this page', function () {
    readySmtpAccount(25);
    config(['mail.default' => 'tesserarr']);
    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page->where('mailer_override', null));

    config(['mail.default' => 'smtp']);
    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page->where('mailer_override', 'smtp'));
});

it('never sends smtp credentials without tls, also when encryption is "if offered"', function (string $encryption, ?string $user, bool $required) {
    $account = mailAccount(['transport' => 'smtp', 'smtp_host' => 'smtp.example.org', 'smtp_port' => 587, 'smtp_encryption' => $encryption, 'smtp_username' => $user, 'smtp_password' => $user === null ? null : bin2hex(random_bytes(8))]);

    expect(app(AccountTransport::class)->smtp($account)->isTlsRequired())->toBe($required);
})->with([
    'auto without sign-in' => ['auto', null, false],
    'auto with sign-in' => ['auto', 'tesserarr', true],
    'starttls' => ['starttls', null, true],
]);

it('opens the page without a confirmation, which only a change needs', function () {
    // The confirmation of task 11 is for one change, not for the page (it
    // shows no secret); the session-wide password confirmation is gone.
    $this->actingAs($this->operator, 'web')->get('/settings/mail')->assertOk();
});

it('keeps the page from accounts without settings.manage', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    ($this->as)($friend)->get('/settings/mail')->assertForbidden();
    ($this->as)($friend)->put('/settings/mail/smtp', [])->assertForbidden();
});

it('saves smtp, keeps the stored password when the field is empty and logs no value', function () {
    $first = bin2hex(random_bytes(8));
    $form = ['host' => 'smtp.example.org', 'port' => 465, 'encryption' => 'tls', 'smtp_username' => 'tesserarr', 'password' => $first, 'from_address' => 'tesserarr@example.org', 'from_name' => 'Media NAS'];
    ($this->as)()->put('/settings/mail/smtp', $form)->assertSessionHasNoErrors();
    ($this->as)()->put('/settings/mail/smtp', [...$form, 'password' => ''])->assertSessionHasNoErrors();

    $account = MailAccount::current();
    expect($account->smtp_password)->toBe($first)
        ->and($account->isReady())->toBeTrue()
        ->and(DB::table('mail_accounts')->value('smtp_password'))->not->toContain($first)
        ->and(DB::table('mail_accounts')->value('from_address'))->not->toContain('tesserarr@example.org');
    $logged = json_encode(mailEntries($this->base, AuditAction::MailSettingsChanged)->pluck('context'));
    expect($logged)->toContain('smtp_password')->not->toContain($first)->not->toContain('tesserarr@example.org');
});

it('takes an smtp server named with an underscore, as container names are', function (string $host) {
    ($this->as)()->put('/settings/mail/smtp', ['host' => $host, 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org'])
        ->assertSessionHasNoErrors();

    expect(MailAccount::current()->smtp_host)->toBe($host);
})->with(['mail_relay', 'Mail_Relay.example.org', 'mail_relay.example.org.']);

it('validates the smtp form', function () {
    ($this->as)()->put('/settings/mail/smtp', ['host' => 'smtp example', 'port' => 70000, 'encryption' => 'ssl3', 'from_address' => 'not-an-address'])
        ->assertSessionHasErrors(['host', 'port', 'encryption', 'from_address']);
});

it('finds the session by a typed url and offers the sign-in methods of the server', function () {
    fakeMailDns();
    Http::fake([
        MAIL_HOST.'/jmap/session' => Http::response(Jmap::fixture('session-anonymous.json')),
        'https://mail.example.org/jmap/' => Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="mail", resource_metadata="https://mail.example.org/.well-known/oauth-protected-resource/jmap/"']),
        'https://mail.example.org/.well-known/oauth-protected-resource/jmap/' => Http::response(Jmap::fixture('protected-resource.json')),
        'https://mail.example.org/.well-known/oauth-authorization-server' => Http::response(Jmap::fixture('authorization-server.json')),
    ]);

    ($this->as)()->post('/settings/mail/discover', ['from_address' => 'tesserarr@example.org', 'session_url' => MAIL_HOST.'/jmap/session'])->assertSessionHasNoErrors();

    $pending = app(MailSetup::class)->pending(MailAccount::current());
    expect($pending['methods'])->toBe(['device', 'code', 'token', 'password'])
        ->and($pending['session_url'])->toBe(MAIL_HOST.'/jmap/session')
        ->and(MailAccount::current()->state)->toBe(MailAccount::UNCONFIGURED);
    expect(mailEntries($this->base, AuditAction::MailSignInStarted)->sole()->context)->toMatchArray(['step' => 'discover', 'source' => 'manual']);
});

it('answers a failed discovery with its reason and refuses private hosts until allowed', function () {
    fakeMailDns(['intranet.example.org' => [implode('.', [10, 20, 0, 5])]]);
    Http::preventStrayRequests();
    Http::fake([
        'https://intranet.example.org/jmap/session' => Http::response(Jmap::fixture('session-anonymous.json')),
        '*' => Http::response('', 404),
    ]);

    ($this->as)()->post('/settings/mail/discover', ['from_address' => 'tesserarr@example.org', 'session_url' => 'https://intranet.example.org/jmap/session'])
        ->assertSessionHasErrors(['discover' => __('mail.error.private_address')]);
    expect(mailEntries($this->base, AuditAction::MailSignInStarted)->sole()->outcome)->toBe(AuditOutcome::Denied);
    Http::assertNothingSent();

    app(Settings::class)->set(MailSetup::ALLOW_PRIVATE_HOSTS, true, Actor::cli('test'));
    ($this->as)()->post('/settings/mail/discover', ['from_address' => 'tesserarr@example.org', 'session_url' => 'https://intranet.example.org/jmap/session'])->assertSessionDoesntHaveErrors(['session_url']);
    expect(app(MailSetup::class)->pending(MailAccount::current())['session_url'] ?? null)->toBe('https://intranet.example.org/jmap/session');
});

it('signs in with a device code and becomes ready', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    fakeJmapServer([], [
        'https://mail.example.org/auth/register' => Http::response(['client_id' => 'swc1.EXAMPLE_client'], 201),
        'https://mail.example.org/auth/device' => Http::response(Jmap::fixture('device-authorization.json')),
        'https://mail.example.org/auth/token' => Http::sequence([
            Http::response(['error' => 'authorization_pending'], 400),
            Http::response(Jmap::fixture('token.json')),
        ]),
    ]);
    pendingDiscovery();

    ($this->as)()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY])->assertSessionHasNoErrors();
    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page
        ->where('pending.step', 'device')
        ->where('pending.device.user_code', 'WDJB-MJHT')
        ->where('pending.device.verification_uri_complete', 'https://mail.example.org/device?user_code=WDJB-MJHT')
        ->missing('pending.device.device_code'));

    // Too early: answered without asking the server.
    ($this->as)()->post('/settings/mail/device/poll')->assertSessionHasNoErrors();
    Http::assertSentCount(2);

    CarbonImmutable::setTestNow('2026-12-01 10:00:06');
    ($this->as)()->post('/settings/mail/device/poll')->assertSessionHasNoErrors();
    expect(MailAccount::current()->state)->toBe(MailAccount::UNCONFIGURED);
    CarbonImmutable::setTestNow('2026-12-01 10:00:12');
    ($this->as)()->post('/settings/mail/device/poll')->assertSessionHasNoErrors();

    $account = MailAccount::current();
    expect($account->isReady())->toBeTrue()
        ->and($account->jmap_auth)->toBe('oauth')
        ->and($account->oauth_client_id)->toBe('swc1.EXAMPLE_client')
        ->and($account->oauth_refresh_token)->toBe('EXAMPLE_refresh_token_one')
        ->and($account->oauth_pending)->toBeNull()
        ->and(DB::table('mail_accounts')->value('oauth_refresh_token'))->not->toContain('EXAMPLE_refresh_token_one');
    expect(mailEntries($this->base, AuditAction::MailConnected)->sole()->context)->toBe(['method' => 'device']);
    CarbonImmutable::setTestNow();
});

it('starts the authorization code sign-in and completes it on the callback', function () {
    fakeJmapServer([], ['https://mail.example.org/auth/token' => Http::response(Jmap::fixture('token.json'))]);
    pendingDiscovery();

    $location = ($this->as)()->post('/settings/mail/code', ['discovery' => MAIL_DISCOVERY, 'client_id' => 'tesserarr'], ['X-Inertia' => 'true'])->assertStatus(409)->headers->get('X-Inertia-Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
    expect($location)->toStartWith('https://mail.example.org/login?')
        ->and($query['redirect_uri'])->toBe(url('admin/mail/oauth/callback'))
        ->and($query['code_challenge_method'])->toBe('S256');

    // A callback that is not ours (another state, or none) is refused and leaves the sign-in in progress.
    foreach (['state=forged&code=x', 'code=x', 'state[]=forged&code=x'] as $foreign) {
        ($this->as)()->get('/admin/mail/oauth/callback?'.$foreign)->assertRedirect('/settings/mail')->assertSessionHasErrors('code');
    }
    Http::assertNotSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/token');
    ($this->as)()->get('/admin/mail/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'EXAMPLE_code']))->assertRedirect('/settings/mail')->assertSessionHasNoErrors();

    expect(MailAccount::current()->isReady())->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/token' && $r['code_verifier'] !== null && $r['redirect_uri'] === url('admin/mail/oauth/callback'));
});

it('connects with a token or an app password only when the session may send', function () {
    fakeJmapServer();
    pendingDiscovery();
    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'token', 'secret' => 'EXAMPLE_token'])->assertSessionHasNoErrors();
    expect(MailAccount::current()->jmap_auth)->toBe('token')->and(MailAccount::current()->isReady())->toBeTrue();
});

it('makes a reconnected account ready even when a worker flagged the old sign-in meanwhile', function () {
    readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(),
        'oauth_client_id' => 'c',
        'oauth_access_token' => 'EXAMPLE_access_old',
        'oauth_refresh_token' => 'EXAMPLE_refresh_old',
        'oauth_expires_at' => now()->addHour(),
    ]);
    pendingDiscovery();
    $session = Jmap::json('session.json');
    $session['apiUrl'] = MAIL_HOST.'/jmap/';
    $session['uploadUrl'] = MAIL_HOST.'/jmap/upload/{accountId}/';
    Http::fake([MAIL_HOST.'/jmap/session' => function () use ($session) {
        // While the new credentials are verified, a worker's refresh of the
        // old grant is refused (MailAccountTokenStore::markReauthRequired).
        app(MailAccountTokenStore::class)->markReauthRequired('1');

        return Http::response($session);
    }]);
    fakeJmapServer();

    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'token', 'secret' => 'EXAMPLE_token'])->assertSessionHasNoErrors();

    $account = MailAccount::current();
    expect($account->state)->toBe(MailAccount::READY)
        ->and($account->jmap_auth)->toBe('token')
        ->and($account->isReady())->toBeTrue();
});

it('refuses a token or an app password whose session may not send', function () {
    fakeMailDns();
    $session = Jmap::json('session-without-submission.json');
    $session['apiUrl'] = MAIL_HOST.'/jmap/';
    $session['uploadUrl'] = MAIL_HOST.'/jmap/upload/{accountId}/';
    Http::fake([MAIL_HOST.'/jmap/session' => Http::response($session)]);
    pendingDiscovery();
    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'password', 'jmap_username' => 'tesserarr', 'secret' => bin2hex(random_bytes(8))])
        ->assertSessionHasErrors(['secret' => __('mail.error.missing_mail_scope')]);
    expect(MailAccount::current()->isReady())->toBeFalse();
});

it('renews the access token with the rotated refresh token before sending', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    fakeJmapServer(extra: ['https://mail.example.org/auth/token' => Http::response(['access_token' => 'EXAMPLE_access_two', 'refresh_token' => 'EXAMPLE_refresh_two', 'expires_in' => 3600])]);
    readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(),
        'oauth_client_id' => 'swc1.EXAMPLE_client',
        'oauth_access_token' => 'EXAMPLE_access_one',
        'oauth_refresh_token' => 'EXAMPLE_refresh_one',
        'oauth_expires_at' => CarbonImmutable::now()->addSeconds(30),
    ]);

    $message = (new Email)->from('tesserarr@example.org')->to('sam@example.invalid')->subject('x')->text('y');
    app(AccountTransport::class)->send($message, new Envelope(new Address('tesserarr@example.org'), [new Address('sam@example.invalid')]));

    Http::assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/token' && $r['refresh_token'] === 'EXAMPLE_refresh_one');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/jmap/session') && $r->hasHeader('Authorization', 'Bearer EXAMPLE_access_two'));
    expect(MailAccount::current()->oauth_refresh_token)->toBe('EXAMPLE_refresh_two');
    CarbonImmutable::setTestNow();
});

it('flags reauth_required on invalid_grant and keeps the mark', function () {
    fakeJmapServer([], ['https://mail.example.org/auth/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(),
        'oauth_client_id' => 'c',
        'oauth_access_token' => 'EXAMPLE_access_one',
        'oauth_refresh_token' => 'EXAMPLE_refresh_one',
        'oauth_expires_at' => now()->subMinute(),
    ]);

    expect(fn () => app(MailAccountTokenStore::class)->lock('1', fn () => throw new ReauthRequired))->toThrow(ReauthRequired::class);
    expect(fn () => (new TokenRefresher(new TokenEndpoint(app(Factory::class)), app(MailAccountTokenStore::class)))
        ->accessToken('1', 'https://mail.example.org/auth/token', 'c'))->toThrow(ReauthRequired::class);

    $account = MailAccount::current();
    expect($account->state)->toBe(MailAccount::REAUTH_REQUIRED)
        ->and($account->oauth_refresh_token)->toBeNull()
        ->and($account->isReady())->toBeFalse();
    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page->where('account.state', 'reauth_required'));
});

it('serialises concurrent refreshes per account with an advisory lock', function () {
    $advisory = fn () => DB::table('pg_locks')->where('locktype', 'advisory')->where('pid', DB::raw('pg_backend_pid()'))->where('granted', true)->count();
    $before = $advisory();

    // The refresh runs while this process holds the lock of the account (a
    // second process waits at pg_advisory_xact_lock until the commit).
    expect(app(MailAccountTokenStore::class)->lock('1', $advisory))->toBe($before + 1);
});

it('reports an error, and saves nothing, when the account was disconnected while the new sign-in was verified', function () {
    pendingDiscovery();
    $session = Jmap::json('session.json');
    $session['apiUrl'] = MAIL_HOST.'/jmap/';
    $session['uploadUrl'] = MAIL_HOST.'/jmap/upload/{accountId}/';
    Http::fake([MAIL_HOST.'/jmap/session' => function () use ($session) {
        // A second tab disconnects the account while the new credentials are verified.
        MailAccount::query()->whereKey(1)->delete();

        return Http::response($session);
    }]);
    fakeJmapServer();
    $connected = mailEntries($this->base, AuditAction::MailConnected)->count();

    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'token', 'secret' => 'EXAMPLE_token'])
        ->assertSessionHasErrors(['secret' => 'The mail account was disconnected meanwhile. Set it up again.']);

    expect(MailAccount::query()->count())->toBe(0)
        ->and(mailEntries($this->base, AuditAction::MailConnected))->toHaveCount($connected);
});

it('writes the account from the settings page under the lock of the token refresh', function () {
    $held = [];
    MailAccount::saving(function () use (&$held) {
        $held[] = DB::table('pg_locks')->where('locktype', 'advisory')->where('pid', DB::raw('pg_backend_pid()'))->where('granted', true)->count();
    });
    MailAccount::deleting(function () use (&$held) {
        $held[] = DB::table('pg_locks')->where('locktype', 'advisory')->where('pid', DB::raw('pg_backend_pid()'))->where('granted', true)->count();
    });

    ($this->as)()->put('/settings/mail/smtp', ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org'])->assertSessionHasNoErrors();
    $smtp = $held;
    fakeJmapServer();
    pendingDiscovery();
    $held = [];
    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'token', 'secret' => 'EXAMPLE_token'])->assertSessionHasNoErrors();
    $connect = $held;
    $held = [];
    ($this->as)()->delete('/settings/mail')->assertSessionHasNoErrors();

    // The connect writes the account once (replace); the discovery before it is no writer of tokens.
    expect($smtp)->toBe([1])->and($connect)->toBe([1])->and($held)->toBe([1]);
    MailAccount::flushEventListeners();
});

it('never sends the tokens of a new sign-in to the server of the account it replaced', function () {
    fakeJmapServer(extra: ['https://mail.example.org/auth/token' => Http::response(['access_token' => 'EXAMPLE_access_two', 'refresh_token' => 'EXAMPLE_refresh_two', 'expires_in' => 3600])]);
    // A worker read the account (grant A) before the operator signed in anew (grant B).
    $snapshot = readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(),
        'oauth_client_id' => 'swc1.EXAMPLE_client_a',
        'oauth_access_token' => 'EXAMPLE_access_a',
        'oauth_refresh_token' => 'EXAMPLE_refresh_a',
        'oauth_expires_at' => now()->subMinute(),
    ]);
    MailAccount::query()->whereKey(1)->firstOrFail()->forceFill([
        'jmap_session_url' => 'https://other.example.org/jmap/session',
        'oauth_client_id' => 'swc1.EXAMPLE_client_b',
        'oauth_access_token' => 'EXAMPLE_access_b',
        'oauth_refresh_token' => 'EXAMPLE_refresh_b',
        'oauth_expires_at' => now()->subMinute(),
    ])->save();

    expect(fn () => app(AccountTransport::class)->jmapClient($snapshot))
        ->toThrow(fn (JmapException $e) => expect($e->reason)->toBe('account_changed'));

    Http::assertNothingSent();
    expect(MailAccount::current()->oauth_refresh_token)->toBe('EXAMPLE_refresh_b');
});

it('lets the second of two concurrent device polls finish quietly when the first completed the sign-in', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    fakeMailDns();
    Http::fake(['https://mail.example.org/auth/token' => function () {
        // Meanwhile the poll of another tab completed and saved the account.
        MailAccount::query()->whereKey(1)->firstOrFail()->forceFill([
            'transport' => 'jmap', 'state' => MailAccount::READY, 'oauth_pending' => null, 'from_address' => 'tesserarr@example.org',
            'jmap_session_url' => 'https://mail.example.org/jmap/session', 'jmap_auth' => 'oauth', 'oauth_access_token' => 'EXAMPLE_access_won',
        ])->save();

        return Http::response(['error' => 'invalid_grant'], 400);
    }]);
    pendingDiscovery([
        'step' => 'device',
        'client_id' => 'c',
        'device' => ['device_code' => 'EXAMPLE_device', 'user_code' => 'ABCD-EFGH', 'verification_uri' => 'https://mail.example.org/device', 'verification_uri_complete' => null, 'interval' => 5, 'expires_at' => now()->addMinutes(5)->toIso8601String(), 'next_poll_at' => now()->toIso8601String()],
    ]);

    ($this->as)()->post('/settings/mail/device/poll')->assertSessionHasNoErrors();

    expect(MailAccount::current()->oauth_access_token)->toBe('EXAMPLE_access_won')
        ->and(mailEntries($this->base, AuditAction::MailConnected)->where('outcome', AuditOutcome::Denied))->toBeEmpty();
    CarbonImmutable::setTestNow();
});

it('sends a test mail to the own address and reports a failure by its reason', function () {
    // The clock is frozen, so both entries carry the very same timestamp (compared to the microsecond below). The
    // order of the two outcomes is then not decided by a clock that ticks between the requests; mailEntries() lists
    // them by id. (This does not prove that the order comes from the id: PostgreSQL returns equal rows in insertion
    // order, so the same list would come out of an unordered select.)
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);

    ($this->as)()->post('/settings/mail/test')->assertSessionHasNoErrors()->assertSessionHas('status', 'mail.test.sent');
    expect(quoted_printable_decode((string) $sink->received()))->toContain('To: operator@example.invalid');
    $sink->stop();

    readySmtpAccount(Tests\Support\closedPort());
    ($this->as)()->post('/settings/mail/test')->assertSessionHasErrors(['test' => __('mail.error.delivery_failed')]);
    $tested = mailEntries($this->base, AuditAction::MailTested);
    expect($tested->map(fn ($entry) => $entry->occurred_at->format('Y-m-d H:i:s.u'))->unique()->all())->toHaveCount(1)
        ->and($tested->pluck('outcome')->all())->toBe([AuditOutcome::Done, AuditOutcome::Denied]);
    CarbonImmutable::setTestNow();

    $friendless = User::factory()->operator()->create();
    ($this->as)($friendless)->post('/settings/mail/test')->assertSessionHasErrors(['test' => __('mail.error.no_own_address')]);
});

it('gives the test mail up after its short budget and says so', function () {
    [$server, $port] = Tests\Support\smtpServer('drip-ehlo');
    readySmtpAccount($port);
    $started = microtime(true);

    ($this->as)()->post('/settings/mail/test')->assertSessionHasErrors(['test' => __('mail.error.smtp_timeout')]);
    $server->stop(0);

    expect(microtime(true) - $started)->toBeLessThan(AccountTransport::REQUEST_BUDGET + 8)
        ->and(__('mail.error.smtp_timeout'))->not->toBe('mail.error.smtp_timeout');
});

it('gives the test mail up when the server answers with too much and says so', function () {
    [$server, $port] = Tests\Support\smtpServer('endless-line');
    readySmtpAccount($port);

    ($this->as)()->post('/settings/mail/test')->assertSessionHasErrors(['test' => __('mail.error.smtp_answer_too_large')]);
    $server->stop(0);

    expect(__('mail.error.smtp_answer_too_large', [], 'en'))->not->toBe('mail.error.smtp_answer_too_large')
        ->and(__('mail.error.smtp_answer_too_large', [], 'de'))->not->toBe(__('mail.error.smtp_answer_too_large', [], 'en'));
});

it('gives the test mail over JMAP the short budget too', function () {
    fakeMailDns();
    readyJmapAccount();
    fakeJmapServer();
    $timeouts = new ArrayObject;
    Http::globalMiddleware(fn (callable $next) => function ($request, array $options) use ($next, $timeouts) {
        $timeouts->append($options['timeout']);

        return $next($request, $options);
    });

    ($this->as)()->post('/settings/mail/test')->assertSessionHasNoErrors();

    // Less than the 15 s of one request: what is left of REQUEST_BUDGET, not of the 45 s of the queue.
    expect($timeouts->getArrayCopy())->not->toBeEmpty()->and(max($timeouts->getArrayCopy()))->toBeLessThan((float) AccountTransport::REQUEST_BUDGET);
});

it('sends no test mail while a check of the own key runs already', function () {
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    [$public] = TestKeys::pair();
    $this->operator->forceFill(['pgp_public_key' => trim($public)])->save();
    Cache::lock("pgp-key-check:account:{$this->operator->id}", 60)->get();

    ($this->as)()->post('/settings/mail/test')->assertRedirect()->assertSessionHasErrors(['test' => __('mail.error.key_running')]);
    $sink->stop();

    expect($sink->received())->toBeNull();
});

it('reports an own key that no longer encrypts instead of failing', function (string $kind) {
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    [$public] = TestKeys::pair($kind);
    // Stored while it still encrypted; it expired or was revoked since.
    $this->operator->forceFill(['pgp_public_key' => $public])->save();

    ($this->as)()->post('/settings/mail/test')->assertRedirect()->assertSessionHasErrors(['test' => __('mail.error.key_invalid')]);
    $sink->stop();

    expect($sink->received())->toBeNull();
    $entry = mailEntries($this->base, AuditAction::MailTested)->sole();
    expect($entry->outcome)->toBe(AuditOutcome::Denied)
        ->and($entry->context)->toMatchArray(['reason' => 'key_invalid', 'key' => $kind]);
})->with(['expired', 'revoked']);

it('saves the rule for recipients without a key and the private host switch', function () {
    ($this->as)()->put('/settings/mail/policy', ['without_key' => 'withhold', 'allow_private_hosts' => true])->assertSessionHasNoErrors();

    expect(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::Withhold)
        ->and(app(Settings::class)->get(MailSetup::ALLOW_PRIVATE_HOSTS))->toBeTrue();
    ($this->as)()->put('/settings/mail/policy', ['without_key' => 'drop', 'allow_private_hosts' => 'x'])->assertSessionHasErrors(['without_key', 'allow_private_hosts']);
});

it('disconnects the account', function () {
    readySmtpAccount(25);
    ($this->as)()->delete('/settings/mail')->assertSessionHasNoErrors();

    expect(MailAccount::query()->count())->toBe(0)
        ->and(mailEntries($this->base, AuditAction::MailDisconnected))->toHaveCount(1);
});

it('lets an account address be entered only once the account can send', function () {
    config(['mail.default' => 'tesserarr']);
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $policy = app(AccountEmailPolicy::class);

    expect($policy->refusal())->toBe('no_transport');
    readySmtpAccount(25);
    expect($policy->refusal())->toBeNull();
});

it('says a mail account that needs a new sign-in needs a new sign-in, on both address pages', function () {
    config(['mail.default' => 'tesserarr']);
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    readyJmapAccount('oauth', ['state' => MailAccount::REAUTH_REQUIRED]);
    $user = User::factory()->withRole(Roles::USER)->create();
    $reason = fn (Assert $page) => $page->where('email.entry.allowed', false)->where('email.entry.reason', 'reauth_required');

    expect(app(AccountEmailPolicy::class)->refusal())->toBe('reauth_required');
    ($this->as)($user)->get('/account')->assertInertia($reason);
    ($this->as)()->get("/users/{$user->id}")->assertInertia($reason);
    ($this->as)($user)->from('/account')->put('/account/email', ['email' => 'a@example.org'])
        ->assertSessionHasErrors(['email' => 'The mail account needs a new sign-in. The operator can do that under Settings → Mail.']);

    // Switched off stays the first reason, and a ready account lifts it.
    app(Settings::class)->set(AccountEmailPolicy::SETTING, false, Actor::cli('test'));
    expect(app(AccountEmailPolicy::class)->refusal())->toBe('switched_off');
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    readyJmapAccount('oauth', ['state' => MailAccount::READY, 'oauth_access_token' => 'EXAMPLE_access', 'oauth_expires_at' => now()->addHour()]);
    expect(app(AccountEmailPolicy::class)->refusal())->not->toBe('reauth_required');
});

it('never hands the browser a sign-in page that is not https', function (string $url) {
    pendingDiscovery([
        'step' => 'device',
        'client_id' => 'c',
        'device' => ['device_code' => 'EXAMPLE_device', 'user_code' => 'ABCD-EFGH', 'verification_uri' => 'https://mail.example.org/device', 'verification_uri_complete' => $url, 'interval' => 5, 'expires_at' => now()->addMinutes(5)->toIso8601String(), 'next_poll_at' => now()->toIso8601String()],
    ]);

    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page
        ->where('pending.device.verification_uri', 'https://mail.example.org/device')
        ->where('pending.device.verification_uri_complete', null));
    // The stored sign-in is refused when polled, not followed.
    ($this->as)()->post('/settings/mail/device/poll')->assertSessionHasErrors(['device' => __('mail.error.invalid_device_response')]);
})->with(['javascript:alert(1)', 'data:text/html,x', 'http://mail.example.org/device', '/device']);

it('never redirects to an authorization endpoint that is not https', function (string $url) {
    $metadata = Tests\Support\authorizationServerFixture()->toArray();
    $metadata['authorization_endpoint'] = $url;
    pendingDiscovery(['metadata' => $metadata]);

    $response = ($this->as)()->post('/settings/mail/code', ['discovery' => MAIL_DISCOVERY, 'client_id' => 'tesserarr'], ['X-Inertia' => 'true']);

    $response->assertSessionHasErrors(['code' => __('mail.error.invalid_metadata')]);
    expect($response->headers->get('X-Inertia-Location'))->toBeNull();
})->with(['javascript:alert(1)', 'data:text/html,x', 'http://mail.example.org/login', '/login']);

it('never flashes the mail secret, the sender address or a mail user name into the session', function () {
    $secret = bin2hex(random_bytes(8));
    $flashed = fn () => json_encode(session()->getOldInput());

    // password without a username fails validation: Laravel flashes the old input.
    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'password', 'secret' => $secret])->assertSessionHasErrors('jmap_username');
    expect($flashed())->toContain('password')->not->toContain($secret);
    ($this->as)()->post('/settings/mail/secret', ['discovery' => MAIL_DISCOVERY, 'method' => 'nope', 'jmap_username' => 'jmap-user@example.invalid', 'secret' => $secret])->assertSessionHasErrors('method');
    expect($flashed())->toContain('nope')->not->toContain('jmap-user@example.invalid')->not->toContain($secret);
    ($this->as)()->post('/settings/mail/discover', ['from_address' => 'sender@example.invalid', 'session_url' => 'http://not-https'])->assertSessionHasErrors('session_url');
    expect($flashed())->toContain('not-https')->not->toContain('sender@example.invalid');
    ($this->as)()->put('/settings/mail/smtp', ['host' => 'smtp.example.org', 'port' => 0, 'encryption' => 'tls', 'smtp_username' => 'smtp-user@example.invalid', 'from_address' => 'x@example.invalid'])->assertSessionHasErrors('port');
    expect($flashed())->toContain('smtp.example.org')->not->toContain('smtp-user@example.invalid');
});

it('uses the client id the operator typed for a device sign-in when the server registers no clients', function () {
    $metadata = Tests\Support\authorizationServerFixture()->toArray();
    $metadata['registration_endpoint'] = null;
    fakeMailDns();
    Http::fake(['https://mail.example.org/auth/device' => Http::response(Jmap::fixture('device-authorization.json'))]);
    pendingDiscovery(['metadata' => $metadata]);

    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page->where('pending.registers', false));
    ($this->as)()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY, 'client_id' => 'tesserarr-device'])->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/device' && $r['client_id'] === 'tesserarr-device');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/auth/register'));
});

// Issue 215: Stalwart refuses the registration of a client for the device flow. The page said "(unknown)".
it('says what to do when the mail server refuses to register a client for the device sign-in', function (int $status, string $body, string $contentType, string $reason) {
    fakeMailDns();
    Http::fake(['https://mail.example.org/auth/register' => Http::response($body, $status, ['Content-Type' => $contentType])]);
    pendingDiscovery();

    ($this->as)()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY])
        ->assertSessionHasErrors(['client_id' => __("mail.error.{$reason}")])
        ->assertSessionDoesntHaveErrors(['device']);

    $message = __("mail.error.{$reason}");
    expect($message)->not->toContain('unknown')->not->toBe("mail.error.{$reason}")
        // The follow-up: a client id of the server's administrator, a token, an app password.
        ->and($message)->toContain(__('mail_settings.field.client_id'))
        ->and(mailEntries($this->base, AuditAction::MailSignInStarted)->where('outcome', AuditOutcome::Denied)->first()->context)->toBe(['step' => 'device', 'reason' => $reason]);
    // Nothing of what the server said is shown.
    expect(session('errors')->first('client_id'))->not->toContain('deserialization')->not->toContain('sam@');
})->with([
    'a problem document without an error code' => [400, '{"type":"about:blank","title":"Bad Request","status":400,"detail":"JSON deserialization failed for sam@example.invalid"}', 'application/problem+json', 'registration_rejected'],
    'invalid_client_metadata' => [400, '{"error":"invalid_client_metadata","error_description":"The device_code grant is not available to dynamically registered clients."}', 'application/json', 'invalid_client_metadata'],
    // Every refusal ends at the field with a next step, not at "The step failed (...)" under the device button.
    'an error code the page has no text for' => [400, '{"error":"invalid_software_statement"}', 'application/json', 'registration_rejected'],
    'an unauthorized registration' => [401, '{"error":"access_denied"}', 'application/json', 'registration_rejected'],
    'an error text that is no code' => [400, '{"error":"Invalid statement for sam@example.invalid!"}', 'application/json', 'registration_rejected'],
    'an answer that is no registration' => [200, '{"hello":"world"}', 'application/json', 'registration_unavailable'],
]);

it('offers the client id field after a refused registration, and keeps the sign-in options', function () {
    fakeMailDns();
    Http::fake(['https://mail.example.org/auth/register' => Http::response('{"status":400}', 400, ['Content-Type' => 'application/problem+json'])]);
    pendingDiscovery();

    ($this->as)()->from('/settings/mail')->followingRedirects()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY])->assertInertia(fn (Assert $page) => $page
        ->where('pending.registers', true)
        ->where('errors.client_id', __('mail.error.registration_rejected'))
        ->has('pending.methods'));
});

it('does not let a refused registration take away the typed client id', function () {
    fakeMailDns();
    Http::fake([
        'https://mail.example.org/auth/register' => Http::response('{"status":400}', 400, ['Content-Type' => 'application/problem+json']),
        'https://mail.example.org/auth/device' => Http::response(Jmap::fixture('device-authorization.json')),
    ]);
    pendingDiscovery();

    ($this->as)()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY])->assertSessionHasErrors('client_id');
    ($this->as)()->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY, 'client_id' => 'tesserarr-device'])->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/device' && $r['client_id'] === 'tesserarr-device');
});

it('names an unknown delivery in the test mail instead of a failure of the server', function (string $reason, string $expected) {
    readyJmapAccount('token');
    Mail::extend('tesserarr', fn () => new FlakyTransport);
    config(['mail.default' => 'tesserarr']);
    FlakyTransport::reset($reason);

    ($this->as)()->post('/settings/mail/test')->assertSessionHasErrors(['test' => __("mail.error.{$expected}")]);
})->with([
    'a delivery that may have gone out' => ['unknown_unverifiable', 'submission_unknown'],
    'a draft that stays' => ['draft', 'draft_not_removed'],
    'a connection that failed' => ['connection', 'delivery_failed'],
]);
