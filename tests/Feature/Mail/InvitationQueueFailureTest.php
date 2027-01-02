<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\MailDelivery;
use App\Mail\RecoveryInvitationMail;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

use function Tests\Support\readySmtpAccount;

/*
| The invitation is committed before its mail is queued. When queuing fails (the queue is a table of the same
| database), the person who issued it still gets the link, and is told that no mail went out. The log names the
| class of the failure only.
*/

/**
 * A queue that refuses the mail of an invitation, with a failure whose message holds what a failed insert would hold.
 * Every other job is taken and dropped: the notice to the account of a recovery is queued inside the transaction
 * that makes the link (OutgoingMail::queueWithin) and stands or falls with it.
 */
function brokenQueue(): void
{
    app('queue')->addConnector('broken', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config)
        {
            return new class extends SyncQueue
            {
                public function push($job, $data = '', $queue = null)
                {
                    $mail = $job instanceof SendQueuedMailable ? $job->mailable : null;
                    if ($mail instanceof InvitationMail || $mail instanceof RecoveryInvitationMail) {
                        throw new RuntimeException('insert into jobs failed: sam@example.invalid');
                    }

                    return null;
                }

                public function later($delay, $job, $data = '', $queue = null)
                {
                    return $this->push($job, $data, $queue);
                }
            };
        }
    });
    config(['queue.connections.broken' => ['driver' => 'broken'], 'queue.default' => 'broken']);
}

beforeEach(function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedLocalPort());
    $this->log = storage_path('logs/queue-probe-'.bin2hex(random_bytes(4)).'.log');
    config(['logging.default' => 'probe', 'logging.channels.probe' => ['driver' => 'single', 'path' => $this->log, 'level' => 'debug']]);
    brokenQueue();
    $this->operator = User::factory()->operator()->create(['username' => 'alex']);
    User::factory()->operator()->create();
});

afterEach(fn () => @unlink($this->log));

function probeLog(): string
{
    return is_file(test()->log) ? (string) file_get_contents(test()->log) : '';
}

it('answers that the mail was not queued, logs and audits it without the address', function () {
    $issued = app(InvitationService::class)->issue(Actor::console());

    expect(app(InvitationMailer::class)->send($issued, 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::QueueFailed);

    $id = (int) $issued->invitation->getKey();
    $entry = AuditEntry::query()->where('action', AuditAction::InvitationMailFailed->value)->sole();
    expect($entry->context)->toEqual(['invitation' => $id, 'reason' => 'queue_failed'])
        ->and(AuditEntry::query()->where('action', AuditAction::InvitationMailed->value)->exists())->toBeFalse()
        ->and(probeLog())->toContain('could not be queued')->toContain('RuntimeException')
        // Where it failed, for a fault of the program: a path inside the project and the line, never the message.
        ->toContain('"file":"tests/Feature/Mail/InvitationQueueFailureTest.php"')->toMatch('/"line":\d+/')
        ->not->toContain(base_path())->not->toContain('insert into jobs')
        ->not->toContain('sam@')->not->toContain($issued->plainToken);
});

function failQueries(string $part): void
{
    DB::beforeExecuting(function (string $query) use ($part) {
        if (str_contains($query, $part)) {
            throw new RuntimeException('the database is away: sam@example.invalid');
        }
    });
}

it('keeps the link when the database fails before the mail is queued', function (string $part, bool $recovery) {
    $sam = User::factory()->withConfirmedEmail('sam@example.invalid')->create(['username' => 'sam']);
    $issued = $recovery
        ? app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $sam)
        : app(InvitationService::class)->issue(Actor::console());
    failQueries($part);

    $delivery = app(InvitationMailer::class)->send($issued, $recovery ? null : 'sam@example.invalid', null, Actor::console());

    expect($delivery)->toBe(MailDelivery::QueueFailed)
        ->and(probeLog())->toContain('could not be queued')->not->toContain('sam@')
        ->toContain('"file":"tests/Feature/Mail/InvitationQueueFailureTest.php"')->toMatch('/"line":\d+/');
})->with([
    'the account of a recovery' => ['from "users"', true],
    'the check for a way to send mail' => ['"mail_accounts"', false],
]);

it('says that the mail went out when only the audit entry of it fails', function () {
    Queue::fake();
    $issued = app(InvitationService::class)->issue(Actor::console());
    failQueries('insert into "audit_entries"');

    $delivery = app(InvitationMailer::class)->send($issued, 'sam@example.invalid', null, Actor::console());

    expect($delivery)->toBe(MailDelivery::Plain)
        ->and(probeLog())->toContain('could not be written to the audit log')->not->toContain('sam@')
        ->toContain('"file":"tests/Feature/Mail/InvitationQueueFailureTest.php"')->toMatch('/"line":\d+/');
    Queue::assertPushed(SendQueuedMailable::class);
});

it('keeps the link in the answer of the interface', function () {
    $response = test()->actingAs($this->operator, 'web')->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/invitations', ['email' => 'sam@example.invalid'])
        ->assertCreated()->assertJsonPath('mail', 'queue_failed');

    expect($response->json('url'))->toStartWith(url('/invite').'#');
});

it('keeps the link in the answer of the token path', function () {
    $token = $this->operator->createToken('script', ['invitations.create'])->plainTextToken;

    $response = test()->withToken($token)->postJson('/api/v1/invitations', ['email' => 'sam@example.invalid'])
        ->assertCreated()->assertJsonPath('mail', 'queue_failed');

    expect($response->json('url'))->toStartWith(url('/invite').'#');
});

it('keeps the link after a factor reset, when the factor is gone already', function () {
    $sam = User::factory()->withConfirmedEmail('sam@example.invalid')->create(['username' => 'sam']);
    withConfirmedTotp($sam);

    $response = test()->actingAs($this->operator, 'web')->withHeader('X-Requested-With', 'tesserarr')
        ->withSession(confirmedFor($this->operator, SecurityAction::ResetFactors))
        ->postJson("/api/v1/app/users/{$sam->id}/factors/reset", ['factor' => 'totp', 'send_mail' => true])
        ->assertCreated()->assertJsonPath('mail', 'queue_failed');

    expect($response->json('url'))->toStartWith(url('/invite').'#')
        ->and($sam->fresh()?->two_factor_secret)->toBeNull();
});
