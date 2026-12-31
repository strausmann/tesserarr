<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Mail\MailQueuePurge;
use App\Mail\RecoveryRejectedMail;
use App\Mail\Transport\SmtpAnswerTooLarge;
use App\Mail\Transport\SmtpTooSlow;
use App\Models\User;
use App\Support\SelfTest\Checks\WorkerCheck;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/*
| The notice about a rejected recovery (ADR-0037) follows the rules of every
| mail to an account on the queue: its end is in the audit log, and nothing of
| it is kept for an account that is gone.
*/

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'slow', 'mail.mailers.slow' => ['transport' => 'slow']]);
    Mail::extend('slow', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new SmtpTooSlow;
        }

        public function __toString(): string
        {
            return 'slow://';
        }
    });
});

function queueRejectedNotice(User $user): void
{
    Mail::to('sam@example.invalid')->queue((new RecoveryRejectedMail('kim', 'Tesserarr', '2026-12-31 10:00 UTC', 'password'))->forAccount($user->id)->withSuppliedKey());
}

it('records a rejection notice that was given up for time, with that reason', function () {
    $user = User::factory()->create();
    queueRejectedNotice($user);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    $entry = AuditEntry::query()->where('action', 'mail.account_failed')->sole();
    expect($entry->context)->toEqual(['kind' => 'recovery_rejected', 'reason' => 'smtp_timeout'])
        ->and((string) DB::table('failed_jobs')->value('exception'))->toContain(':smtp_timeout')->not->toContain('sam@example.invalid');
});

it('records a delivery given up for the size of the answer, also for the self-test', function () {
    Mail::extend('slow', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new SmtpAnswerTooLarge;
        }

        public function __toString(): string
        {
            return 'slow://';
        }
    });
    $user = User::factory()->create();
    queueRejectedNotice($user);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);
    app(Heartbeat::class)->beat(Heartbeat::workerName('database'));

    expect(AuditEntry::query()->where('action', 'mail.account_failed')->sole()->context)
        ->toEqual(['kind' => 'recovery_rejected', 'reason' => 'smtp_answer_too_large'])
        ->and(app(WorkerCheck::class)->run()->params)->toBe(['count' => 1, 'reasons' => 'smtp_answer_too_large']);
});

it('keeps no job of a rejection notice whose account is gone, or that was taken from a worker', function () {
    $user = User::factory()->create();
    queueRejectedNotice($user);
    $payload = (string) DB::table('jobs')->value('payload');
    $purge = app(MailQueuePurge::class);
    expect($purge->mayBeStored($payload))->toBeTrue();

    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp()]);
    $purge->forget($user->id, []);
    // Held by a worker: left to it, which judges the mail before it sends.
    expect(DB::table('jobs')->count())->toBe(1);

    $user->delete();
    expect($purge->mayBeStored($payload))->toBeFalse();

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);
    expect(DB::table('failed_jobs')->count())->toBe(0);
});
