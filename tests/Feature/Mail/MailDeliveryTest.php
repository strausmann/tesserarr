<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use const Tests\Support\MAIL_HOST;

use App\Mail\ComposesAppMail;
use App\Mail\ConfirmEmailMail;
use App\Mail\HeaderBootstrapMail;
use App\Mail\InvitationMail;
use App\Mail\MailAccount;
use App\Mail\MailAccountTokenStore;
use App\Mail\MailDeliveryFailed;
use App\Mail\MailSendLedger;
use App\Mail\PlexBootstrapMail;
use App\Mail\RecoveryInvitationMail;
use App\Mail\SendAttempt;
use App\Mail\TestMail;
use App\Mail\Transport\AccountTransport;
use App\Support\ExpiredCacheRows;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Strausmann\JmapClient\Exceptions\DraftNotRemoved;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapTransportException;
use Strausmann\JmapClient\SendLedger;
use Strausmann\JmapClient\Tests\Support as Jmap;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\Support\Mail\FlakyTransport;

use function Tests\Support\fakeMailDns;
use function Tests\Support\readyJmapAccount;

/*
| The delivery of a queued mail (issue 202). The queue may try a mail again
| (tries, backoff), so every attempt has to be the same message: one
| Message-ID for the life of the job, so that the JMAP client can ask the
| account whether the mail went out. What cannot be checked is not tried
| again. Nothing in a failed job names the recipient or the link.
*/

const DELIVERY_LINK = 'https://tesserarr.example.org/invitation#EXAMPLE';

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
    Mail::extend('flaky', fn () => new FlakyTransport);
    FlakyTransport::reset();
});

/** The mailables of the application that go through the queue. */
function queuedMailables(): array
{
    return [
        'invitation' => fn () => new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'),
        'recovery' => fn () => new RecoveryInvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr', 'alice'),
        'confirmation' => fn () => new ConfirmEmailMail(DELIVERY_LINK, 60, 'alice'),
        'test' => fn () => new TestMail('Tesserarr', 'jmap'),
        'plex' => fn () => new PlexBootstrapMail('alice'),
        'header' => fn () => new HeaderBootstrapMail('alice'),
    ];
}

/** Makes every job of the queue available now (a released job waits for its backoff). */
function releaseJobs(): void
{
    DB::table('jobs')->update(['available_at' => 0]);
}

it('sends every attempt of a mail with the same Message-ID, and different mails with different ones', function (Closure $make) {
    Mail::to('sam@example.invalid')->queue($make());
    Mail::to('sam@example.invalid')->queue($make());
    FlakyTransport::reset('connection', 'connection');

    foreach ([1, 2, 3, 4] as $round) {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
        releaseJobs();
    }
    $seen = FlakyTransport::$seen;

    // Two jobs, the first attempt of each fails (the failures are used up in order), then both go out.
    expect($seen)->toHaveCount(4)
        ->and(array_unique($seen))->toHaveCount(2)
        ->and($seen[0])->toMatch('/^<[0-9a-f]{32}@[a-z0-9.-]+>$/')
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
    // Each attempt of a job carries the id of that job.
    expect(array_count_values($seen))->each->toBe(2);
})->with(queuedMailables());

it('does not put the id of the mail into the address of the recipient or the link', function () {
    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

    expect(FlakyTransport::$seen[0])->not->toContain('sam')->not->toContain('EXAMPLE');
});

it('waits between the attempts, and lets one attempt run for longer than the client needs', function (Closure $make) {
    $mail = $make();

    expect($mail->backoff)->toBe([30, 120])
        ->and($mail->timeout)->toBeGreaterThan(JmapClient::SEND_BUDGET)
        // A job that runs longer than retry_after goes to a second worker while the first one still sends.
        ->and((int) config('queue.connections.database.retry_after'))->toBeGreaterThan($mail->timeout);
    // The worker of the image tries three times; the backoff above is what lies between the attempts.
    expect(count($mail->backoff))->toBe(3 - 1);
})->with(queuedMailables());

// A guard over source text, and why it is no behaviour test: the number of tries is the flag of the worker process
// (docker/entrypoint.sh, role worker), which no test of the application starts the way the image does. It reads the
// text, so a comment that holds the same words would satisfy it, and it knows only the `database` connection (it does
// not see another QUEUE_CONNECTION or another command line). It names the file and the line it looked at.
it('keeps the tries at the worker of the image, where the backoff above counts them', function () {
    $entrypoint = file(base_path('docker/entrypoint.sh'), FILE_IGNORE_NEW_LINES) ?: [];
    // The worker of the default queue, where mail goes (the rescan worker has a queue of its own).
    $lines = array_keys(array_filter($entrypoint, fn (string $line) => str_contains($line, 'queue:work') && ! str_contains($line, '--queue=') && ! str_starts_with(ltrim($line), '#')));

    expect($lines)->not->toBeEmpty('docker/entrypoint.sh starts no queue:work (the worker role)');
    foreach ($lines as $number) {
        expect(str_contains($entrypoint[$number], '--tries=3'))->toBeTrue('docker/entrypoint.sh:'.($number + 1).' starts a worker without --tries=3');
    }
    // The last attempt of the client (the one that says "unknown") is the last attempt of the worker.
    preg_match('/--tries=(\d+)/', $entrypoint[$lines[0]], $tries);
    expect((int) ($tries[1] ?? 0))->toBe(JmapClient::ATTEMPTS, 'JmapClient::ATTEMPTS and the --tries= of docker/entrypoint.sh must be the same number');
    // retry_after of the connection the worker uses: the one this test reads, and the timeout of a mail stays below it.
    expect((int) config('queue.connections.'.config('queue.default').'.retry_after'))->toBeGreaterThan((new InvitationMail(DELIVERY_LINK, 'x', 'T'))->timeout);
});

it('releases a failed attempt with its backoff', function () {
    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    FlakyTransport::reset('connection');
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);

    $job = DB::table('jobs')->first();
    expect($job)->not->toBeNull()
        ->and((int) $job->attempts)->toBe(1)
        ->and((int) $job->available_at - time())->toBeBetween(25, 35)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('does not try again what it could send twice', function (string $failure, string $reason) {
    $address = 'probe-'.Str::lower(Str::random(6)).'@example.invalid';
    Mail::to($address)->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    FlakyTransport::reset($failure);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
    releaseJobs();
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);

    $failed = DB::table('failed_jobs')->first(['payload', 'exception']);
    expect(FlakyTransport::$seen)->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and($failed)->not->toBeNull()
        ->and((string) $failed->exception)->toContain(MailDeliveryFailed::class)->toContain($reason)
        ->not->toContain($address)->not->toContain('EXAMPLE')->not->toContain('invitation#')
        ->and((string) $failed->payload)->not->toContain($address)->not->toContain('EXAMPLE');
})->with([
    'unknown outcome that cannot be checked' => ['unknown_unverifiable', 'submission_unknown'],
    'a draft that stays and cannot be found again' => ['draft', 'draft_not_removed'],
]);

it('tries an unknown outcome again when the account can be asked', function () {
    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    FlakyTransport::reset('unknown');

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);

    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('keeps the reason and the retry decision of a JMAP failure in MailDeliveryFailed, and nothing else', function () {
    $unknown = MailDeliveryFailed::from(JmapTransportException::from(new SubmissionUnknown(false, 'x')));
    $plain = MailDeliveryFailed::from(new TransportException('550 <sam@example.invalid> rejected', 550));

    expect($unknown->retry)->toBeFalse()->and($unknown->reason)->toBe('submission_unknown')
        ->and($unknown->getMessage())->toContain('submission_unknown')->not->toContain('sam@')
        ->and($plain->retry)->toBeFalse()->and($plain->reason)->toBeNull()
        ->and($plain->getMessage())->not->toContain('sam@')
        ->and($plain->getCode())->toBe(550);
});

// The whole chain over JMAP: the first attempt loses the answer to the submission, the account holds the message.
/**
 * A JMAP server that does what it is asked, with the failures a test asks for, and a record of what it was asked. The
 * mail is "there" once it was imported; a look finds it by its Message-ID.
 *
 * @param  array<string, mixed>  $server  the record: uploads (Message-IDs), imported, submissions, lookups (calls of the
 *                                        look), scanAfter, and the switches: lost (the connection drops after the next
 *                                        submission), refuseUpload (the next upload fails before anything is sent),
 *                                        lookupFails (every look answers serverFail), busy (the look into the folders is unclear), headerBlind (the search index
 *                                        does not know the mail: the header search finds nothing, the folders show it)
 */
function fakeDeliveryServer(array &$server): void
{
    $server += ['uploads' => [], 'imported' => null, 'submissions' => 0, 'lookups' => 0, 'scanAfter' => null, 'lost' => false, 'refuseUpload' => false, 'lookupFails' => false, 'busy' => false, 'headerBlind' => false];
    $session = Jmap::json('session.json');
    $session['apiUrl'] = MAIL_HOST.'/jmap/';
    $session['uploadUrl'] = MAIL_HOST.'/jmap/upload/{accountId}/';
    fakeMailDns();
    readyJmapAccount('token');
    config(['mail.default' => 'tesserarr']);
    Http::preventStrayRequests();
    Http::fake([
        MAIL_HOST.'/jmap/session' => Http::response($session),
        MAIL_HOST.'/jmap/upload/*' => function (Request $r) use (&$server) {
            if ($server['refuseUpload']) {
                $server['refuseUpload'] = false;

                throw new ConnectionException('cURL error 7: Failed to connect');
            }
            preg_match('/^Message-ID: <([^>\r\n]+)>/mi', $r->body(), $id);
            $server['uploads'][] = $id[1] ?? '';

            return Http::response(Jmap::fixture('upload.json'), 201);
        },
        MAIL_HOST.'/jmap/' => function (Request $r) use (&$server) {
            // The read of the folders begins with a call that only asks for the state of the account: it has no part in what the fake answers.
            $calls = array_values(array_filter(json_decode($r->body(), true)['methodCalls'], fn (array $call) => $call[2] !== 'base'));
            $answer = fn (string $fixture) => json_decode(Jmap::fixture($fixture), true);
            switch ($calls[0][0]) {
                case 'Mailbox/query':
                    return Http::response(Jmap::fixture('mailboxes.json'));
                case 'Identity/get':
                    return Http::response(Jmap::fixture('identities.json'));
                case 'Email/query':
                    $server['lookups']++;
                    if ($server['lookupFails']) {
                        return Http::response(Jmap::fixture('lookup-server-fail.json'));
                    }
                    if (isset($calls[0][1]['filter']['inMailbox'])) {
                        $server['scanAfter'] ??= $calls[0][1]['filter']['after'];
                        if ($server['busy']) {
                            return Http::response(Jmap::fixture('scan-error.json'));
                        }
                        $body = $answer($server['imported'] !== null ? 'scan-found-sent.json' : 'scan-none.json');
                        if ($server['imported'] !== null) {
                            $body['methodResponses'][2][1]['list'][0]['messageId'] = [$server['imported']];
                        }

                        return Http::response($body);
                    }
                    $wanted = trim($calls[0][1]['filter']['header'][1], '<>');
                    $found = $server['imported'] === $wanted && ! $server['headerBlind'];
                    $body = $answer($found ? 'lookup-found-sent.json' : 'lookup-none.json');
                    if ($found) {
                        $body['methodResponses'][1][1]['list'][0]['messageId'] = [$wanted];
                    }

                    return Http::response($body);
                case 'EmailSubmission/query':
                    return Http::response(Jmap::fixture($server['submissions'] > 0 ? 'submissions-found.json' : 'submissions-none.json'));
                case 'Email/import':
                    $server['imported'] = end($server['uploads']);
                    $server['submissions']++;
                    if ($server['lost']) {
                        $server['lost'] = false;

                        throw new ConnectionException('cURL error 28: Operation timed out');
                    }

                    return Http::response(Jmap::fixture('import-and-submit.json'));
            }
            throw new LogicException('unexpected call '.$calls[0][0]);
        },
    ]);
}

function workOnce(int $tries = 3): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => $tries]);
}

function queueInvitation(): void
{
    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
}

it('sends the first attempt at once, even when every look at the account would fail', function () {
    // Review N1: nothing can be there twice yet, and a busy or failing account must not keep a normal mail from going out.
    $server = ['lookupFails' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce();

    expect($server['submissions'])->toBe(1)->and($server['lookups'])->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('sends nothing a second time when the answer of the first attempt was lost', function () {
    $server = ['lost' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce();
    // The server has the mail; the worker got no answer and keeps the job.
    expect($server['submissions'])->toBe(1)->and(DB::table('jobs')->count())->toBe(1)->and(DB::table('failed_jobs')->count())->toBe(0);

    releaseJobs();
    workOnce();

    expect($server['submissions'])->toBe(1)
        ->and($server['uploads'])->toHaveCount(1)
        ->and($server['uploads'][0])->toMatch('/^[0-9a-f]{32}@/')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('finds the mail in the Sent folder when the search index does not know it yet, and sends nothing a second time', function () {
    $server = ['lost' => true, 'headerBlind' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce();
    releaseJobs();
    workOnce();

    expect($server['submissions'])->toBe(1)->and($server['uploads'])->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('sends the second attempt when the first one stopped before anything was sent', function () {
    $server = ['refuseUpload' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce();
    expect($server['submissions'])->toBe(0)->and(DB::table('jobs')->count())->toBe(1);

    releaseJobs();
    workOnce();

    // It looked first (an attempt had begun), found nothing, and sent.
    expect($server['lookups'])->toBeGreaterThan(0)->and($server['submissions'])->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('does not send a second time after queue:retry of a mail whose outcome was unknown', function () {
    // queue:retry starts the count of the queue again: the record of the first attempt is what says "look first".
    $server = ['lost' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce(1);
    expect($server['submissions'])->toBe(1)->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(1);

    $this->artisan('queue:retry', ['id' => ['all']]);
    workOnce(1);

    expect($server['submissions'])->toBe(1)->and($server['uploads'])->toHaveCount(1)
        ->and($server['lookups'])->toBeGreaterThan(0)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('looks first when the queue says it is the second attempt, whatever the record says', function () {
    $server = ['lost' => true];
    fakeDeliveryServer($server);
    queueInvitation();
    workOnce();
    // The record of the first attempt is gone (the cache was cleared).
    Cache::flush();
    releaseJobs();
    workOnce();

    expect($server['submissions'])->toBe(1)->and($server['uploads'])->toHaveCount(1);
});

it('tries the look again while attempts are left, and says unknown only at the last one', function () {
    $server = ['lost' => true, 'busy' => true, 'headerBlind' => true];
    fakeDeliveryServer($server);

    queueInvitation();
    workOnce();
    foreach ([2, 3] as $attempt) {
        releaseJobs();
        workOnce();
        // Nothing is sent again; the look is tried again until the last attempt.
        expect($server['submissions'])->toBe(1);
    }

    $failed = DB::table('failed_jobs')->first(['exception']);
    expect($failed)->not->toBeNull()
        ->and((string) $failed->exception)->toContain(MailDeliveryFailed::class)->toContain('submission_unknown')->not->toContain('lookup_unclear')->not->toContain('sam@');
});

it('hands the time the mail was queued to the client, so that the look into the folders reaches back that far', function () {
    $this->travelTo('2026-12-23 10:00:00');
    $server = ['lost' => true, 'headerBlind' => true];
    fakeDeliveryServer($server);

    // Queued at 10:00:00 (the id carries it); the second attempt looks, from five minutes before.
    queueInvitation();
    $this->travel(20)->seconds();
    workOnce();
    releaseJobs();
    workOnce();

    expect($server['scanAfter'])->toBe('2026-12-23T09:55:00Z');
});

it('gives every mailable of the application the delivery rules', function () {
    $mailables = collect(glob(app_path('Mail/*Mail.php')))->map(fn (string $file) => 'App\\Mail\\'.basename($file, '.php'))
        ->filter(fn (string $class) => is_subclass_of($class, Mailable::class))->values();

    expect($mailables)->toContain(InvitationMail::class, TestMail::class);
    foreach ($mailables as $class) {
        expect(array_key_exists(ComposesAppMail::class, class_uses($class)))->toBeTrue("{$class} must use ComposesAppMail: tries, backoff, one Message-ID, no retry of what cannot be checked");
    }
});

it('names the reason of a refusal whose draft stayed in the failure, and nothing of the recipient', function () {
    $failure = MailDeliveryFailed::from(JmapTransportException::from(new DraftNotRemoved(true, 'forbiddenToSend')));

    expect($failure->failure)->toBe(JmapTransportException::class.':draft_not_removed:forbiddenToSend')
        ->and($failure->reason)->toBe('draft_not_removed')
        ->and($failure->getMessage())->not->toContain('@');
    // A refusal text that is no error type is not carried along.
    expect(MailDeliveryFailed::from(JmapTransportException::from(new DraftNotRemoved(true, 'no good: sam@example.invalid')))->failure)->toEndWith(':draft_not_removed:unknown');
});

it('counts the time of the token refresh against the time of one send', function () {
    $account = readyJmapAccount();
    $transport = app(AccountTransport::class);
    $client = $transport->jmapClient($account, microtime(true) - 40);

    $budget = (new ReflectionProperty($client, 'budget'))->getValue($client);
    expect($budget)->toBeLessThan(5.1)->toBeGreaterThan(0.0);
    expect((new ReflectionProperty($transport->jmapClient($account, microtime(true) - 100), 'budget'))->getValue($transport->jmapClient($account, microtime(true) - 100)))->toBe(0.0);
    expect((new ReflectionProperty($transport->jmapClient($account), 'budget'))->getValue($transport->jmapClient($account)))->toBe((float) JmapClient::SEND_BUDGET);
});

it('does not wait for the lock of a token refresh for longer than the send may take', function () {
    $store = app(MailAccountTokenStore::class);
    $seen = $store->lock('1', fn () => DB::selectOne("select current_setting('lock_timeout') as t")->t);

    expect($seen)->toBe(MailAccountTokenStore::LOCK_WAIT.'s')
        ->and(MailAccountTokenStore::LOCK_WAIT)->toBeLessThan(JmapClient::SEND_BUDGET);
});

it('turns a refused token refresh into the classified failure, without what the server said', function () {
    // Review S1: making the client refreshes the token; its failure must leave the way a failure of the send does.
    readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(),
        'oauth_client_id' => 'c',
        'oauth_access_token' => 'EXAMPLE_access_one',
        'oauth_refresh_token' => 'EXAMPLE_refresh_one',
        'oauth_expires_at' => now()->subMinute(),
    ]);
    fakeMailDns();
    config(['mail.default' => 'tesserarr']);
    Http::preventStrayRequests();
    Http::fake(['https://mail.example.org/auth/token' => Http::response('{"status":503,"detail":"refresh refused for sam@example.invalid with EXAMPLE_server_text"}', 503, ['Content-Type' => 'application/problem+json'])]);

    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1]);

    $failed = DB::table('failed_jobs')->first(['exception']);
    expect($failed)->not->toBeNull()
        ->and((string) $failed->exception)->toStartWith(MailDeliveryFailed::class)->toContain('http_503')
        ->not->toContain('sam@')->not->toContain('EXAMPLE_server_text')->not->toContain('refresh refused');
});

it('gives the emergency mailer the same ledger, so that it follows the same rules as far as it can without a queue', function () {
    config(['mail.mailers.jmap' => ['transport' => 'jmap', 'session_url' => MAIL_HOST.'/jmap/session', 'token' => 'EXAMPLE_token']]);
    $transport = Mail::mailer('jmap')->getSymfonyTransport();
    $client = (new ReflectionProperty($transport, 'client'))->getValue($transport)();

    expect((new ReflectionProperty($client, 'ledger'))->getValue($client))->toBeInstanceOf(MailSendLedger::class);
});

it('counts the sends of a mail in the ledger and never keeps an address', function () {
    $ledger = app(MailSendLedger::class);
    $id = '6955b900aabbccddeeff00112233@example.org';

    expect($ledger->begin($id))->toBe(0)->and($ledger->begin($id))->toBe(1)->and($ledger->begin($id))->toBe(2)
        ->and($ledger->begin('other@example.org'))->toBe(0);
    // The queue's own count is a second witness.
    expect(SendAttempt::during(3, fn () => $ledger->begin('third@example.org')))->toBe(2)->and(SendAttempt::current())->toBe(1);
});

it('names a lock timeout of the token refresh as such, and any other database failure without its text', function (string $sqlstate, string $reason) {
    $before = fn (string $code) => (function () use ($code) {
        $pdo = new PDOException('SQLSTATE: select * from mail_accounts where secret = EXAMPLE_sql_text');
        (new ReflectionProperty(PDOException::class, 'code'))->setValue($pdo, $code);

        return new QueryException('pgsql', 'select * from mail_accounts where secret = ?', ['EXAMPLE_sql_text'], $pdo);
    })();
    readyJmapAccount('oauth', [
        'oauth_metadata' => Tests\Support\authorizationServerFixture()->toArray(), 'oauth_client_id' => 'c', 'oauth_access_token' => 'EXAMPLE_access_one',
        'oauth_refresh_token' => 'EXAMPLE_refresh_one', 'oauth_expires_at' => now()->subMinute(),
    ]);
    fakeMailDns();
    Http::preventStrayRequests();
    Http::fake(['https://mail.example.org/auth/token' => fn () => throw $before($sqlstate)]);

    $send = fn () => app(AccountTransport::class)->send((new Email)->from('tesserarr@example.org')->to('sam@example.invalid')->subject('x')->text('y'));

    expect($send)->toThrow(function (TransportException $e) use ($reason) {
        expect($e->getMessage())->toContain($reason)->not->toContain('EXAMPLE_sql_text')->not->toContain('select');
    });
})->with([
    'the lock wait ran out' => ['55P03', 'token_lock_timeout'],
    'another database failure' => ['23505', 'database_failed'],
]);

it('removes the expired rows of the database cache and its locks, whatever wrote them, and nothing else', function () {
    config(['cache.default' => 'database']);
    $prefix = (string) config('cache.prefix');
    DB::table('cache')->insert([
        ['key' => $prefix.'mail-send:expired', 'value' => 'i:2;', 'expiration' => time() - 10],
        ['key' => $prefix.'mail-send:current', 'value' => 'i:1;', 'expiration' => time() + 1000],
        ['key' => $prefix.'other:expired', 'value' => 'i:1;', 'expiration' => time() - 10],
        ['key' => 'another-app:expired', 'value' => 'i:1;', 'expiration' => time() - 10],
    ]);

    DB::table('cache_locks')->insert([
        ['key' => $prefix.'lock:expired', 'owner' => 'a', 'expiration' => time() - 10],
        ['key' => $prefix.'lock:held', 'owner' => 'b', 'expiration' => time() + 1000],
    ]);

    expect(app(ExpiredCacheRows::class)->prune())->toBe(3)
        ->and(DB::table('cache_locks')->pluck('key')->all())->toBe([$prefix.'lock:held'])
        ->and(DB::table('cache')->orderBy('key')->pluck('key')->all())->toBe(['another-app:expired', $prefix.'mail-send:current']);
});

it('keeps a failed job for a shorter time than the note of its mail, so that queue:retry still looks first', function () {
    expect(MailSendLedger::FAILED_JOBS_KEPT_HOURS)->toBeLessThan(MailSendLedger::TTL_DAYS * 24);

    $command = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'queue:prune-failed'));
    expect($command)->not->toBeNull()->and((string) $command->command)->toContain('--hours='.MailSendLedger::FAILED_JOBS_KEPT_HOURS);
});

it('plans no pruning of failed jobs where none are kept', function () {
    $schedule = (function (): array {
        config(['queue.failed.driver' => 'null']);
        $fresh = new Schedule;
        $kept = app(Schedule::class);
        app()->instance(Schedule::class, $fresh);
        Facade::clearResolvedInstance(Kernel::class);
        $events = [];
        // routes/console.php registers on the Schedule facade: load it against the empty schedule.
        Illuminate\Support\Facades\Schedule::swap($fresh);
        require base_path('routes/console.php');
        foreach ($fresh->events() as $event) {
            $events[] = (string) $event->command;
        }
        app()->instance(Schedule::class, $kept);

        return $events;
    })();

    expect(implode("\n", $schedule))->not->toContain('queue:prune-failed');
});

it('gives every mail an id of its own when it is queued, also when the same instance is queued twice', function () {
    $mail = new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr');
    Mail::to('sam@example.invalid')->queue($mail);
    Mail::to('sam@example.invalid')->queue($mail);
    foreach ([1, 2] as $round) {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
    }

    // Two mails, two Message-IDs: the second is no repeat of the first, and nothing treats it as sent already.
    expect(FlakyTransport::$seen)->toHaveCount(2)->and(array_unique(FlakyTransport::$seen))->toHaveCount(2);
});

it('stops before it sends when the record of the sends cannot be made, and says only that', function () {
    $server = [];
    fakeDeliveryServer($server);
    app()->instance(SendLedger::class, new class implements SendLedger
    {
        public function begin(string $messageId): int
        {
            throw new RuntimeException('cache table broke: select * from cache where key = EXAMPLE_sql_text');
        }

        public function queuedAt(string $rfc5322): ?int
        {
            return null;
        }
    });

    queueInvitation();
    workOnce(1);

    $failed = DB::table('failed_jobs')->first(['exception']);
    expect($server['submissions'])->toBe(0)->and($server['uploads'])->toBe([])
        ->and($failed)->not->toBeNull()
        ->and((string) $failed->exception)->toContain('ledger_unavailable')->not->toContain('EXAMPLE_sql_text')->not->toContain('select');
});

it('keeps the whole Message-ID of a queued mail when the sender changes before a retry', function () {
    // Review (Codex): the domain is part of the id; an alias set between two attempts must not change what the retry looks for.
    $server = ['lost' => true, 'headerBlind' => true];
    fakeDeliveryServer($server);
    MailAccount::current()->forceFill(['from_address' => 'tesserarr@example.org'])->save();

    queueInvitation();
    workOnce();
    MailAccount::current()->forceFill(['from_address' => 'alias@other.example.net'])->save();
    releaseJobs();
    workOnce();

    expect($server['submissions'])->toBe(1)->and($server['uploads'])->toHaveCount(1)
        ->and($server['uploads'][0])->toEndWith('@example.org')
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});
