<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use const Tests\Support\MAIL_HOST;

use App\Mail\ComposesAppMail;
use App\Mail\ConfirmEmailMail;
use App\Mail\HeaderBootstrapMail;
use App\Mail\InvitationMail;
use App\Mail\MailDeliveryFailed;
use App\Mail\PlexBootstrapMail;
use App\Mail\RecoveryInvitationMail;
use App\Mail\TestMail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapTransportException;
use Strausmann\JmapClient\Tests\Support as Jmap;
use Symfony\Component\Mailer\Exception\TransportException;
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
        ->and((int) config('queue.connections.database.retry_after'))->toBeGreaterThan($mail->timeout)
        ->and(file_get_contents(base_path('docker/entrypoint.sh')))->toContain('queue:work --sleep=3 --tries=3');
    // The worker of the image tries three times; the backoff above is what lies between the attempts.
    expect(count($mail->backoff))->toBe(3 - 1);
})->with(queuedMailables());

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
        ->and($plain->retry)->toBeTrue()->and($plain->reason)->toBeNull()
        ->and($plain->getMessage())->not->toContain('sam@')
        ->and($plain->getCode())->toBe(550);
});

// The whole chain over JMAP: the first attempt loses the answer to the submission, the account holds the message.
it('sends nothing a second time when the answer of the first attempt was lost', function () {
    $server = ['uploads' => [], 'imported' => null, 'submissions' => 0, 'lost' => true];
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
            preg_match('/^Message-ID: <([^>\r\n]+)>/mi', $r->body(), $id);
            $server['uploads'][] = $id[1] ?? '';

            return Http::response(Jmap::fixture('upload.json'), 201);
        },
        // A JMAP server that does what it is asked, and whose connection drops once after the submission.
        MAIL_HOST.'/jmap/' => function (Request $r) use (&$server) {
            $calls = json_decode($r->body(), true)['methodCalls'];
            $answer = fn (string $fixture) => json_decode(Jmap::fixture($fixture), true);
            switch ($calls[0][0]) {
                case 'Mailbox/query':
                    return Http::response(Jmap::fixture('mailboxes.json'));
                case 'Identity/get':
                    return Http::response(Jmap::fixture('identities.json'));
                case 'Email/query':
                    $wanted = trim($calls[0][1]['filter']['header'][1], '<>');
                    $found = $server['imported'] === $wanted;
                    $body = $answer($found ? 'lookup-found.json' : 'lookup-none.json');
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

    Mail::to('sam@example.invalid')->queue(new InvitationMail(DELIVERY_LINK, '2026-12-31 10:00 UTC', 'Tesserarr'));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
    // The server has the mail; the worker got no answer and keeps the job.
    expect($server['submissions'])->toBe(1)->and(DB::table('jobs')->count())->toBe(1)->and(DB::table('failed_jobs')->count())->toBe(0);

    releaseJobs();
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);

    expect($server['submissions'])->toBe(1)
        ->and($server['uploads'])->toHaveCount(1)
        ->and($server['uploads'][0])->toMatch('/^[0-9a-f]{32}@/')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('gives every mailable of the application the delivery rules', function () {
    $mailables = collect(glob(app_path('Mail/*Mail.php')))->map(fn (string $file) => 'App\\Mail\\'.basename($file, '.php'))
        ->filter(fn (string $class) => is_subclass_of($class, Mailable::class))->values();

    expect($mailables)->toContain(InvitationMail::class, TestMail::class);
    foreach ($mailables as $class) {
        expect(array_key_exists(ComposesAppMail::class, class_uses($class)))->toBeTrue("{$class} must use ComposesAppMail: tries, backoff, one Message-ID, no retry of what cannot be checked");
    }
});
