<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Invitations\InvitationService;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\RecipientKey;
use App\Support\SelfTest\Checks\WorkerCheck;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\FlakyTransport;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\readyJmapAccount;

/*
| A mail the queue gives up is counted as not delivered (WorkerCheck), and an
| invitation says so in the audit log. Neither names an address.
*/

const UNDELIVERED_LINK = 'https://tesserarr.example.org/invitation#EXAMPLE';

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
    Mail::extend('flaky', fn () => new FlakyTransport);
    FlakyTransport::reset();
});

function runWorkerOnce(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
}

it('counts a mail that stopped because the key of the recipient no longer encrypts', function (string $kind) {
    [$public] = TestKeys::pair($kind);
    Mail::to('sam@example.invalid')->queue(new InvitationMail(UNDELIVERED_LINK, '2026-12-31 10:00 UTC', 'Tesserarr', $public));

    runWorkerOnce();

    // Not sent, not in plain text, and not tried again.
    expect(FlakyTransport::$seen)->toBeEmpty()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and((string) DB::table('failed_jobs')->value('exception'))->toContain('key_'.$kind)->not->toContain('sam@');

    app(Heartbeat::class)->beat(Heartbeat::workerName('database'));
    $check = app(WorkerCheck::class)->run();
    expect($check->code)->toBe('mail_failed')->and($check->params)->toBe(['count' => 1, 'reasons' => 'key_'.$kind]);
})->with(['expired', 'revoked']);

it('writes that an invitation mail was not delivered when the queue gives it up', function () {
    readyJmapAccount();
    $issued = app(InvitationService::class)->issue(Actor::console());
    [$public] = TestKeys::pair('normal');
    app(InvitationMailer::class)->send($issued, 'sam@example.invalid', RecipientKey::fromArmored($public), Actor::console());
    // The transport of the test fails in a way the queue does not try again.
    FlakyTransport::reset('unknown_unverifiable');

    runWorkerOnce();

    $entry = AuditEntry::query()->where('action', AuditAction::InvitationMailFailed->value)->sole();
    expect($entry->outcome)->toBe(AuditOutcome::Denied)
        ->and((int) $entry->subject_id)->toBe((int) $issued->invitation->getKey())
        ->and($entry->context)->toEqual(['invitation' => (int) $issued->invitation->getKey(), 'reason' => 'submission_unknown'])
        ->and(json_encode($entry->toArray()))->not->toContain('sam@')->not->toContain('EXAMPLE');
});

it('does not send a waiting invitation mail after the invitation was revoked', function () {
    readyJmapAccount();
    $issued = app(InvitationService::class)->issue(Actor::console());
    app(InvitationMailer::class)->send($issued, 'sam@example.invalid', RecipientKey::fromArmored(TestKeys::pair('normal')[0]), Actor::console());
    app(InvitationService::class)->revoke((int) $issued->invitation->getKey(), Actor::console());

    runWorkerOnce();

    $entry = AuditEntry::query()->where('action', AuditAction::InvitationMailFailed->value)->sole();
    expect(FlakyTransport::$seen)->toBeEmpty()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($entry->context)->toEqual(['invitation' => (int) $issued->invitation->getKey(), 'reason' => 'revoked'])
        ->and(json_encode($entry->toArray()))->not->toContain('sam@')->not->toContain('EXAMPLE');
});
