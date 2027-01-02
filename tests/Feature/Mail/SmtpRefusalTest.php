<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Invitations\InvitationService;
use App\Mail\InvitationMailer;
use App\Mail\MailDeliveryFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Tests\Support\Mail\SmtpSink;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| RFC 5321 4.2.1: a 5yz answer is final, the same request is not to be repeated; 4yz, no connection and no answer are
| worth another attempt. The queue makes three attempts (docker/entrypoint.sh, --tries=3).
*/

beforeEach(function () {
    config(['mail.default' => 'tesserarr', 'queue.default' => 'database']);
    $this->base = (int) AuditEntry::query()->max('id');
});

/** Queues one invitation mail to the SMTP server on $port and lets the worker make one attempt. */
function attemptSmtpMail(int $port): void
{
    readySmtpAccount($port);
    $issued = app(InvitationService::class)->issue(Actor::console());
    app(InvitationMailer::class)->send($issued, 'sam@example.invalid', null, Actor::console());

    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
}

it('gives a mail up at once when the server refuses for good, and still records it', function (string $mode, int $code) {
    Exceptions::fake();
    $sink = new SmtpSink($mode);

    attemptSmtpMail($sink->port);
    $sink->stop();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
    $exception = (string) DB::table('failed_jobs')->value('exception');
    expect($exception)->toContain(MailDeliveryFailed::class)->toContain("code {$code}")->not->toContain('sam@');
    expect(AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::InvitationMailFailed->value)->count())->toBe(1);
    // The log line of the failure stays, as it does for a failure that is tried again.
    Exceptions::assertReported(fn (MailDeliveryFailed $failed) => ! str_contains($failed->getMessage(), 'sam@'));
    Exceptions::assertReportedCount(1);
})->with([
    'the recipient is refused' => ['reject', 550],
    'the session is refused in the greeting' => ['greet554', 554],
]);

it('tries a mail again when the failure may pass', function (string $mode, int $code) {
    Exceptions::fake();
    $sink = $mode === 'closed' ? null : new SmtpSink($mode);

    attemptSmtpMail($sink?->port ?? closedPort());
    $sink?->stop();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->value('attempts'))->toBe(1);
    Exceptions::assertReported(fn (MailDeliveryFailed $failed) => $failed->getCode() === $code && $failed->retry);
})->with([
    'the recipient is deferred' => ['defer', 451],
    'the session is deferred in the greeting' => ['greet421', 421],
    'no connection' => ['closed', 0],
    'no answer in time' => ['hang', 0],
]);

// A sign-in is only sent over TLS (AccountTransport), which the stand-in does not speak: the mailer is asked directly.
it('tells a refused sign-in from one that fails for now', function (string $mode, int $code, bool $retry) {
    $sink = new SmtpSink($mode);
    $smtp = (new EsmtpTransport('127.0.0.1', $sink->port, false))->setUsername('mailer')->setPassword('not-the-password');

    $thrown = null;
    try {
        $smtp->send((new Email)->from('from@example.org')->to('sam@example.invalid')->text('x'));
    } catch (TransportException $e) {
        $thrown = MailDeliveryFailed::from($e);
    }
    $sink->stop();

    expect($thrown?->getCode())->toBe($code)->and($thrown?->retry)->toBe($retry);
})->with([
    'wrong credentials' => ['auth535', 535, false],
    'temporary failure' => ['auth454', 454, true],
]);
