<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\AccountRemoval;
use App\Audit\Actor;
use App\Identity\Identity;
use App\Invitations\InvitationService;
use App\Mail\RecipientKey;
use App\Mfa\SecurityAction;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\Mail\SmtpSink;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Sweep\Ledger;
use Tests\Support\Sweep\LogSweeper;
use Tests\Support\Sweep\SessionDecoder;
use Tests\Support\Sweep\TableSweeper;
use Tests\Support\Sweep\Worker;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| The plain-text sweep (task 23a, Spec 16.16): the final check of task 8a.
| Ten flows run through the application, each with an address made up for
| it (sweep-<random>@example.invalid), and after every step the whole
| application is searched for that address: every text column of every
| table, the stored sessions (as Base64 and decoded), every log file and the
| output of the queue worker. Nowhere may the address stand in plain text.
|
| It runs with the drivers of production and not those of the test kit
| (phpunit.xml sets the queue to `sync` and the session and the cache to
| `array`, so the tables `jobs`, `failed_jobs`, `sessions` and `cache` would
| never be written): the queue, the session and the cache are the database,
| sessions are encrypted, and the log level is `debug`. The environment of the
| run has to say so (the CI job "Privacy sweep"; see CONTRIBUTING.md), because
| phpunit.xml does not override what the shell has set. The mail is sent by
| a real worker process (`queue:work --once`) to a small SMTP server of the
| test or to a port nobody listens on.
|
| The group `privacy` keeps it out of the normal run (phpunit.xml).
*/

uses()->group('privacy');

/**
 * Stops at once when the run does not use the drivers of production: a sweep
 * of tables that are never written passes and proves nothing.
 */
function sweepRequireProductionDrivers(): void
{
    $drivers = [
        'queue.default' => config('queue.default'),
        'session.driver' => config('session.driver'),
        'cache.default' => config('cache.default'),
        'mail.default' => config('mail.default'),
    ];
    expect($drivers)->toBe(
        ['queue.default' => 'database', 'session.driver' => 'database', 'cache.default' => 'database', 'mail.default' => 'tesserarr'],
        'The sweep needs QUEUE_CONNECTION=database SESSION_DRIVER=database CACHE_STORE=database MAIL_MAILER=tesserarr in the environment of the run (CONTRIBUTING.md, "Privacy sweep").',
    );
    expect(config('session.encrypt'))->toBeTrue('The sweep needs SESSION_ENCRYPT=true: the stored sessions are encrypted in production.')
        ->and(config('session.serialization'))->toBe('json', 'The session decoder follows session.serialization=json.');
    expect(config('logging.channels.single.level'))->toBe('debug')
        ->and(explode(',', (string) env('LOG_STACK')))->toContain('single', 'stderr');
}

/** A session in the table holds a validation error for $field (the failure of this request reached the store). */
function sweepRequireStoredError(string $field): void
{
    expect(array_filter(SessionDecoder::sessions(), fn (array $session) => isset($session['errors']['default']['messages'][$field])))
        ->not->toBe([], "No stored session holds the {$field} error.");
}

/** A failed job names a transport failure with this code, in the translated form (class and code, no message). Answers yes or no, never prints the row. */
function sweepFailedWithTransportError(int $code): bool
{
    $needle = sprintf('Mail delivery failed (%s, code %d)', TransportException::class, $code);

    return DB::table('failed_jobs')->get(['exception'])->contains(fn (object $row) => str_contains((string) $row->exception, $needle));
}

/** The logs of this run only, and the two channels that write to the process written to files the sweep can read. */
function sweepPrepareLogs(string $dir): void
{
    foreach (glob(storage_path('logs/*')) ?: [] as $file) {
        @unlink($file);
    }
    LogSweeper::reset();

    config([
        'logging.channels.stderr.handler_with.stream' => $dir.'/stderr.log',
        'logging.channels.access.handler_with.stream' => $dir.'/access.log',
    ]);
    foreach (['stack', 'single', 'daily', 'stderr', 'access'] as $channel) {
        Log::forgetChannel($channel);
    }
    LogSweeper::watchFile('stderr channel', $dir.'/stderr.log');
    LogSweeper::watchFile('access channel', $dir.'/access.log');
}

/** The SMTP account of the settings page pointed at a small SMTP server (or a closed port); the server. */
function sweepMailServer(string $mode = 'ok'): SmtpSink
{
    $sink = new SmtpSink($mode);
    readySmtpAccount($sink->port);

    return $sink;
}

/** The text of the mail the server received, with the transfer encoding undone. */
function sweepReceivedMail(SmtpSink $sink): string
{
    $raw = $sink->received();
    $sink->stop();

    return quoted_printable_decode(str_replace("\r\n", "\n", (string) $raw));
}

/** Starts a new browser: nobody signed in, a session of its own. */
function sweepNewBrowser(): void
{
    // A token request leaves its guard as the default one and its user in the guards of this process.
    app('auth')->shouldUse('web');
    app('auth')->forgetGuards();
    session()->flush();
    session()->regenerate();
    session()->save();
}

/** Makes the next requests those of $user, in a session that is stored (the test client sends no cookie by itself). */
function sweepSignedInAs(User $user): void
{
    sweepNewBrowser();
    test()->be($user);
    session()->save();
}

/**
 * Sends the cookie of the current session along: the session is stored in
 * the database, and a request without its cookie would start a new one.
 */
function sweepSameBrowser(): void
{
    session()->save();
    keepSessionId();
}

/** The part after the # of a link in $mail that contains $path. */
function sweepLinkToken(string $mail, string $path): string
{
    expect(preg_match('~'.preg_quote($path, '~').'#([A-Za-z0-9_-]{20,})~', $mail, $match))->toBe(1, "No {$path} link in the mail.");

    return $match[1];
}

beforeEach(function () {
    $this->sweepDir = sys_get_temp_dir().'/t-sweep-'.bin2hex(random_bytes(4));
    mkdir($this->sweepDir);
    (new RolesSeeder)->run();
});

afterEach(function () {
    foreach (glob($this->sweepDir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($this->sweepDir);
});

it('leaves the test address nowhere in plain text, base64 or decoded session data', function () {
    sweepRequireProductionDrivers();
    sweepPrepareLogs($this->sweepDir);
    $ledger = new Ledger;
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));

    $operator = User::factory()->operator()->withConfirmedEmail($ledger->address('the operator account'))->create(['username' => 'sweep-operator']);
    $bearer = $operator->createToken('sweep', ['invitations.create'])->plainTextToken;
    $ledger->check('operator exists');

    // 1. invite new person with mail ------------------------------------------------------------------------
    $invited = $ledger->address('invite new person with mail');
    $sink = sweepMailServer();
    $response = test()->withToken($bearer)->postJson('/api/v1/invitations', ['email' => $invited, 'note' => 'sweep'])->assertCreated();
    expect($response->json('mail'))->toBe('plain')->and(DB::table('jobs')->count())->toBe(1);
    $ledger->check('invitation mail queued');

    $run = Worker::once('invitation mail');
    expect($run['exit'])->toBe(0)->and(DB::table('jobs')->count())->toBe(0);
    $mail = sweepReceivedMail($sink);
    expect($mail)->toContain($invited);
    $ledger->check('invitation mail delivered');
    $token = sweepLinkToken($mail, '/invite');

    // 2. redeem via password --------------------------------------------------------------------------------
    sweepNewBrowser();
    test()->post('/invite', ['token' => $token])->assertOk();
    sweepSameBrowser();
    test()->post('/invite/reserve', ['token' => $token])->assertRedirect()->assertSessionHasNoErrors();
    $invitation = (int) DB::table('invitations')->value('id');
    sweepSameBrowser();
    test()->post("/invite/{$invitation}/password", ['username' => 'sweep-newcomer', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect();
    $newcomer = User::query()->where('username', 'sweep-newcomer')->firstOrFail();
    $ledger->check('invitation redeemed with a password');

    // 3. request and confirm account email ----------------------------------------------------------------
    $own = $ledger->address('request and confirm account email');
    $sink = sweepMailServer();
    sweepSameBrowser();
    test()->put('/account/email', ['email' => $own])->assertSessionHasNoErrors();
    $ledger->check('confirmation mail queued');
    expect(Worker::once('confirmation mail')['exit'])->toBe(0);
    $mail = sweepReceivedMail($sink);
    expect($mail)->toContain($own);
    $ledger->check('confirmation mail delivered');
    sweepNewBrowser();
    test()->post('/email/confirm', ['token' => sweepLinkToken($mail, '/email/confirm')])->assertRedirect();
    expect($newcomer->refresh()->email_confirmed_at)->not->toBeNull();
    $ledger->check('address confirmed');

    // 4. sign in by email -------------------------------------------------------------------------------------
    sweepNewBrowser();
    sweepSameBrowser();
    test()->post(route('login.store'), ['login' => $own, 'password' => 'a-long-password-1'])->assertRedirect();
    expect(auth('web')->id())->toBe($newcomer->id);
    $ledger->check('signed in by email');

    // 5. failed sign-in by email ---------------------------------------------------------------------------
    $unknown = $ledger->address('failed sign-in by email');
    sweepNewBrowser();
    sweepSameBrowser();
    test()->post(route('login.store'), ['login' => $own, 'password' => 'not-the-password'])->assertSessionHasErrors();
    // The failure was stored: a sweep over sessions that never saw it proves nothing (the session cookie must have gone with the request).
    sweepRequireStoredError('login');
    sweepSameBrowser();
    test()->post(route('login.store'), ['login' => $unknown, 'password' => 'not-the-password'])->assertSessionHasErrors();
    sweepRequireStoredError('login');
    $ledger->check('failed sign-ins by email');

    // 6. oidc first sign-in with provider email ------------------------------------------------------------
    $viaOidc = $ledger->address('oidc first sign-in with provider email');
    $provider = oidcProvider();
    $invitationToken = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    sweepNewBrowser();
    sweepSameBrowser();
    $started = oidcStart($provider, ['intent' => 'redeem', 'token' => $invitationToken]);
    fakeIdp()->willIssue($provider->issuer, [
        'nonce' => $started['nonce'], 'sub' => 'sweep-oidc-subject', 'preferred_username' => 'sweep-oidc', 'name' => 'Oidc Person',
        'email' => $viaOidc, 'email_verified' => true,
    ]);
    sweepSameBrowser();
    test()->get(route('oidc.callback', ['provider' => $provider->slug, 'code' => 'synthetic-code', 'state' => $started['state']]))->assertRedirect(route('home'));
    // The provider's address was taken over and is kept (as ciphertext): there is something to find.
    expect(Identity::query()->where('subject', 'sweep-oidc-subject')->whereNotNull('email_bidx')->count())->toBe(1);
    $ledger->check('first sign-in with oidc');

    // 7. header sign-in with provider email ------------------------------------------------------------------
    $viaHeader = $ledger->address('header sign-in with provider email');
    enableHeaderAuth();
    $invitationToken = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    sweepNewBrowser();
    sweepSameBrowser();
    test()->post(route('header.invitation'), ['token' => $invitationToken])->assertRedirect(route('header.enter'));
    sweepSameBrowser();
    headerEntry(['Remote-User-Id' => 'sweep-portal-subject', 'Remote-Name' => 'Header Person', 'Remote-Email' => $viaHeader])->assertRedirect(route('home'));
    expect(Identity::query()->where('subject', 'sweep-portal-subject')->whereNotNull('email_bidx')->count())->toBe(1);
    $ledger->check('first sign-in with the header');

    // 8. mail failure on closed smtp port, and on servers that name the recipient ------------------
    $refused = $ledger->address('mail failure on closed smtp port');
    readySmtpAccount(closedPort());
    test()->withToken($bearer)->postJson('/api/v1/invitations', ['email' => $refused])->assertCreated();
    $ledger->check('failing mail queued');
    expect(Worker::once('mail to a closed port')['exit'])->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(1);
    // The job failed because the transport did, not for an unrelated reason (decryption, configuration) that would count the same.
    expect(sweepFailedWithTransportError(0))->toBeTrue('The closed port must fail the job as a transport error (code 0).');
    $ledger->check('mail to a closed port failed');

    // A real server names the recipient in its refusal ("550 <address>: Recipient address rejected").
    $named = $ledger->address('mail refused by the server, naming the recipient');
    $sink = sweepMailServer('reject');
    test()->withToken($bearer)->postJson('/api/v1/invitations', ['email' => $named])->assertCreated();
    expect(Worker::once('mail refused by the server')['exit'])->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(2);
    $sink->stop();
    $ledger->check('mail refused by the server');

    // The same refusal on the mailer an operator may choose in an emergency (MAIL_MAILER=smtp): the account transport
    // is not in the way, and only the translation of the mail itself (TranslatesDeliveryFailures) keeps the
    // recipient out of failed_jobs.exception.
    $emergency = $ledger->address('mail refused on the emergency mailer');
    $sink = new SmtpSink('reject');
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $sink->port, 'mail.mailers.smtp.scheme' => null]);
    app('mail.manager')->purge('smtp');
    test()->withToken($bearer)->postJson('/api/v1/invitations', ['email' => $emergency])->assertCreated();
    $ledger->check('emergency mail queued');
    expect(Worker::once('mail refused on the emergency mailer', ['MAIL_MAILER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $sink->port, 'MAIL_SCHEME' => 'smtp'])['exit'])->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(3);
    $sink->stop();
    config(['mail.default' => 'tesserarr']);
    $ledger->check('mail refused on the emergency mailer');

    // 9. validation error on the email field ----------------------------------------------------------------
    $typed = $ledger->address('validation error on the email field');
    sweepSignedInAs($operator);
    sweepSameBrowser();
    test()->put('/account/email', ['email' => $typed.' x'])->assertSessionHasErrors('email');
    // The request left its mark in a stored session: a sweep over sessions that never saw the failure proves nothing.
    expect(array_filter(SessionDecoder::sessions(), fn (array $session) => isset($session['errors']['default']['messages']['email'])))->not->toBe([]);
    $ledger->check('invalid address typed');

    // The same kind of failure on a field that is flashed back on purpose: the stored session must not hold it readable.
    $name = $ledger->displayName('validation error beside a display name');
    sweepSameBrowser();
    test()->patch('/settings/profile', ['username' => 'not allowed@', 'display_name' => $name])->assertSessionHasErrors();
    // The form shows the name again, so the session holds it once decoded (that is what the decoded search must allow) ...
    expect(array_filter(SessionDecoder::sessions(), fn (array $session) => ($session['_old_input']['display_name'] ?? null) === $name))->not->toBe([]);
    $ledger->check('invalid profile form');

    // An address that reaches a logger in spite of the code never handing one over (a message of a library, an
    // exception of a driver): every channel replaces it. Each channel is written to by name, so one that lost its
    // processor shows, and is not covered by the processor of the stack that normally holds it.
    $logged = $ledger->address('an address that reaches a logger');
    foreach (['stack', 'single', 'daily', 'stderr', 'access'] as $channel) {
        Log::channel($channel)->warning("Delivery to {$logged} failed", ['recipient' => $logged, 'exception' => new RuntimeException("550 5.1.1 <{$logged}>: Recipient address rejected")]);
    }
    report(new RuntimeException("Could not deliver to {$logged}"));
    $ledger->check('address handed to the loggers');

    // The sweep looked at something. A search over nothing proves nothing.
    expect(DB::table('sessions')->count())->toBeGreaterThan(5)
        ->and(DB::table('failed_jobs')->count())->toBe(3)
        ->and(DB::table('cache')->count())->toBeGreaterThan(0)
        ->and(LogSweeper::bytes())->toBeGreaterThan(1000)
        // The loggers got the address and replaced it, in the file channel and in the one a container shows.
        ->and(LogSweeper::find('[email]'))->toContain('storage/logs/laravel.log (plain)', 'stderr channel (plain)', 'access channel (plain)')
        ->and(SessionDecoder::sessions())->not->toBe([])
        ->and(TableSweeper::columns())->not->toBe([])
        ->and(count(TableSweeper::columns()))->toBeGreaterThan(40)
        ->and($ledger->checkpoints())->toBeGreaterThan(15);

    // The fingerprint of a PGP key leads to the key on a key server, and there to a name and an address.
    [$public] = TestKeys::pair();
    $fingerprint = RecipientKey::fromArmored($public)->fingerprint;
    // actingAs() signs nobody in, so the session needs the account's sign-in number itself.
    $epoch = [SignInEpoch::SESSION_KEY => $newcomer->refresh()->sign_in_epoch];
    test()->actingAs($newcomer)->withSession($epoch + confirmedFor($newcomer, SecurityAction::PgpKey))
        ->put('/account/pgp-key', ['pgp_public_key' => $public])->assertSessionHasNoErrors();
    test()->actingAs($newcomer->refresh())->withSession($epoch)->get('/account')->assertOk();
    expect($newcomer->refresh()->pgp_public_key)->not->toBeNull();
    foreach ([$fingerprint, strtolower($fingerprint)] as $needle) {
        expect(TableSweeper::find($needle))->toBe([], 'table, pgp fingerprint')
            ->and(SessionDecoder::find($needle))->toBe([], 'session, pgp fingerprint')
            ->and(LogSweeper::find($needle))->toBe([], 'log, pgp fingerprint');
    }

    // 10. the account is removed while a mail for it waits (ADR-0025). Last: it takes the account's stored sessions
    //     with it, which the counts above are about.
    $waiting = $ledger->address('mail waiting for an account that is removed');
    readySmtpAccount(closedPort());
    $queued = DB::table('jobs')->count();
    app(EmailConfirmation::class)->request($newcomer, $waiting, Actor::user($operator));
    // The link to the new address, and the notice to the old one.
    expect(DB::table('jobs')->count())->toBeGreaterThan($queued);
    app(AccountRemoval::class)->remove($newcomer, $operator->refresh());
    expect(DB::table('users')->where('id', $newcomer->id)->exists())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe($queued);
    $ledger->check('account removed');

    // Each flow has one address; the address sits in the application in one form only: the ciphertext.
    expect($ledger->hits())->toBe([]);
    foreach ($ledger->addresses() as $address => $flow) {
        expect(TableSweeper::find($address))->toBe([], "table, {$flow}")
            ->and(SessionDecoder::find($address))->toBe([], "session, {$flow}")
            ->and(LogSweeper::find($address))->toBe([], "log, {$flow}");
    }
});
