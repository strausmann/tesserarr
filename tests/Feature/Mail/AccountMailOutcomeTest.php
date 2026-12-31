<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\OpenLinks;
use App\Mail\ConfirmEmailMail;
use App\Mail\EncryptableMail;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\MailQueuePurge;
use App\Mail\RecordsMailOutcome;
use App\Mail\RecoveryInvitationMail;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\AccountEmailState;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| Every mail to an account ends with one entry in the audit log: sent, withheld
| with the reason, or given up with the reason (ADR-0039). A confirmation link
| that does not go out is also said on the account. Real queue, real worker.
*/

beforeEach(function () {
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    config(['mail.default' => 'array', 'queue.default' => 'database']);
    Mail::purge('array');
});

it('ends every mail of the application in the one trace', function () {
    $mailables = [];
    foreach (glob(app_path('Mail/*.php')) ?: [] as $file) {
        $class = 'App\\Mail\\'.basename($file, '.php');
        if (is_subclass_of($class, Mailable::class)) {
            $mailables[] = $class;
        }
    }
    expect(count($mailables))->toBeGreaterThan(8);

    $trait = (new ReflectionClass(RecordsMailOutcome::class))->getFileName();
    foreach ($mailables as $class) {
        // failed() is the trait's, and send() the one of TranslatesDeliveryFailures, which records the sent mail.
        expect(is_a($class, EncryptableMail::class, true))->toBeTrue($class)
            ->and((new ReflectionMethod($class, 'failed'))->getFileName())->toBe($trait, "$class::failed()")
            ->and(basename((string) (new ReflectionMethod($class, 'send'))->getFileName()))->toBe('TranslatesDeliveryFailures.php', "$class::send()");
    }
});

/** @return list<array{string, string, ?string}> action, kind and reason of the entries about mails to $user */
function accountMailEntries(User $user): array
{
    return AuditEntry::query()
        ->whereIn('action', [AuditAction::AccountMailSent->value, AuditAction::AccountMailFailed->value, AuditAction::AccountMailWithdrawn->value, AuditAction::MailWithheldNoKey->value])
        ->orderBy('id')->get()
        ->filter(fn (AuditEntry $entry) => (int) $entry->getRawOriginal('subject_id') === $user->id)
        ->map(fn (AuditEntry $entry) => [(string) $entry->getRawOriginal('action'), (string) $entry->context['kind'], $entry->context['reason'] ?? null])
        ->values()->all();
}

function workMailQueue(): void
{
    while (DB::table('jobs')->count() > 0) {
        DB::table('jobs')->update(['available_at' => now()->timestamp, 'reserved_at' => null]);
        test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1])->run();
    }
}

function undeliveredOf(User $user): ?string
{
    return AccountEmailState::of($user->fresh() ?? $user, app(AccountEmailPolicy::class), true)['undelivered'];
}

/** An operator enters a new address for an account with the confirmed one old@example.invalid. */
function enterNewAddress(User $target): User
{
    $operator = User::factory()->operator()->create();
    test()->actingAs($operator);
    app(EmailConfirmation::class)->request($target, 'new@example.invalid', Actor::user($operator));

    return $operator;
}

it('records that both address mails were sent', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    enterNewAddress($target);
    workMailQueue();

    expect(accountMailEntries($target))->toBe([
        ['mail.account_sent', 'email_change_requested', null],
        ['mail.account_sent', 'confirm_email', null],
    ])->and(undeliveredOf($target))->toBeNull();
});

it('records an expired key the request could not check, and says it on the account', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    $target->forceFill(['pgp_public_key' => trim(TestKeys::pair('expired')[0])])->save();
    $operator = User::factory()->operator()->create();
    $this->actingAs($operator);
    Cache::lock("pgp-key-check:account:{$operator->id}", 60)->get();

    app(EmailConfirmation::class)->request($target, 'new@example.invalid', Actor::user($operator));
    workMailQueue();

    expect(accountMailEntries($target))->toBe([
        ['mail.withheld_no_key', 'email_change_requested', 'expired'],
        ['mail.withheld_no_key', 'confirm_email', 'expired'],
    ])->and(undeliveredOf($target))->toBe('key');
});

it('records that the mail server took neither mail, and forgets it with the next link', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    $operator = enterNewAddress($target);
    workMailQueue();

    $entries = accountMailEntries($target);
    expect(array_column($entries, 0))->toBe(['mail.account_failed', 'mail.account_failed'])
        ->and(array_column($entries, 1))->toBe(['email_change_requested', 'confirm_email'])
        ->and(undeliveredOf($target))->toBe('delivery');

    app(EmailConfirmation::class)->request($target->fresh(), 'new@example.invalid', Actor::user($operator));

    expect(undeliveredOf($target))->toBeNull();
});

it('records a notice that the policy withholds, at the worker and before the queue', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    enterNewAddress($target);
    app(Settings::class)->set('mail.without_key', 'withhold', Actor::cli('test'));
    workMailQueue();

    expect(accountMailEntries($target))->toBe([
        ['mail.withheld_no_key', 'email_change_requested', 'withhold'],
        ['mail.withheld_no_key', 'confirm_email', 'withhold'],
    ])->and(undeliveredOf($target))->toBe('no_key');
});

it('forgets that the link did not go out once a retry delivers it', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    enterNewAddress($target);
    workMailQueue();
    expect(undeliveredOf($target))->toBe('delivery');

    // The mail server is back: the job keeps the mailer it was queued for.
    config(['mail.mailers.tesserarr' => ['transport' => 'array']]);
    Mail::purge('tesserarr');
    $this->artisan('queue:retry', ['id' => ['all']])->assertExitCode(0);
    workMailQueue();

    expect(undeliveredOf($target))->toBeNull();
});

it('does not claim that a link with an unknown outcome was not sent', function (string $reason, string $state) {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    enterNewAddress($target);
    DB::table('email_confirmations')->where('user_id', $target->id)->update(['undelivered' => $reason]);

    expect(undeliveredOf($target))->toBe($state);
})->with([
    ['submission_unknown', 'unknown'],
    ['draft_not_removed', 'unknown'],
    ['smtp_timeout', 'unknown'],
    ['smtp_answer_too_large', 'unknown'],
    ['max_attempts', 'unknown'],
    ['http_502', 'delivery'],
]);

it('says why the link did not go out only to whom may act on the address', function (array $permissions, ?string $shown) {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    enterNewAddress($target);
    DB::table('email_confirmations')->where('user_id', $target->id)->update(['undelivered' => 'key_expired']);

    $this->actingAs(userWithPermissions($permissions))->get("/users/{$target->id}")
        ->assertInertia(fn ($page) => $page->where('account.id', $target->id)->where('email.pending', 'new@example.invalid')->where('email.undelivered', $shown));
})->with([
    'view only' => [['users.view'], null],
    'manage' => [['users.view', 'users.manage'], 'key'],
]);

/** A recovery link of $target, its mail in the queue. */
function recoveryLinkFor(User $target): void
{
    (new RolesSeeder)->run();
    $by = Actor::user(User::factory()->operator()->create());
    $issued = app(InvitationService::class)->issue($by, InvitationKind::Recovery, $target);
    // The notice that a link was issued is not the link: only the mail with the link stays.
    DB::table('jobs')->delete();
    app(InvitationMailer::class)->send($issued, null, null, $by);
    expect(DB::table('jobs')->count())->toBe(1);
}

/** As the queue marks a job that a worker holds. */
function reserveJobs(int $secondsAgo = 0): void
{
    DB::table('jobs')->update(['reserved_at' => now()->timestamp - $secondsAgo]);
}

function sentAddresses(): array
{
    return app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getEnvelope()->getRecipients()[0]->getAddress())->all();
}

it('leaves a job a worker holds to the worker, which writes the one entry and sends nothing', function (string $change) {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    reserveJobs();

    if ($change === 'account removed') {
        DB::table('users')->where('id', $target->id)->delete();
        app(MailQueuePurge::class)->forget($target->id, ['old@example.invalid']);
    } else {
        // What confirming another address does (EmailConfirmation::confirm).
        app(OpenLinks::class)->revoke(app(OpenLinks::class)->recoveryFor($target->id), Actor::cli('test'), 'email_changed');
        if ($change === 'address changed') {
            $target->forceFill(['email' => 'new@example.invalid', 'email_bidx' => 'x'])->save();
        }
        app(MailQueuePurge::class)->forgetRecoveryLinks($target->id);
    }

    // Neither deleted nor reported while it may be on its way out.
    expect(DB::table('jobs')->count())->toBe(1)->and(accountMailEntries($target))->toBe([]);

    workMailQueue();

    $reason = ['account removed' => 'account_removed', 'address changed' => 'email_changed', 'link revoked' => 'revoked'][$change];
    expect(accountMailEntries($target))->toBe([['mail.account_withdrawn', 'recovery_invitation', $reason]])
        ->and(sentAddresses())->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->with(['account removed', 'address changed', 'link revoked']);

// The last look is after everything that can take long (the key check, the sealing), not when the job was taken.
it('stops a mail that is taken back while the worker already composes it', function (string $change) {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    $invitation = (int) Invitation::query()->value('id');
    DB::table('jobs')->delete();

    $mail = (new RecoveryInvitationMail('https://example.invalid/r', 'tomorrow', 'Tesserarr', 'jane'))
        ->forAccount($target->id)->forInvitation($invitation);
    $mail->withSymfonyMessage(fn () => $change === 'account removed'
        ? DB::table('users')->where('id', $target->id)->delete()
        : DB::table('invitations')->where('id', $invitation)->update(['revoked_at' => now()]));
    Mail::mailer('array')->to('old@example.invalid')->sendNow($mail);

    expect(sentAddresses())->toBe([])
        ->and(accountMailEntries($target))->toBe([['mail.account_withdrawn', 'recovery_invitation', $change === 'account removed' ? 'account_removed' : 'revoked']]);
})->with(['account removed', 'link revoked']);

it('sends the recovery link that still holds, from a job that was taken before', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    reserveJobs();
    workMailQueue();

    expect(sentAddresses())->toBe(['old@example.invalid'])
        ->and(accountMailEntries($target))->toBe([['mail.account_sent', 'recovery_invitation', null]]);
});

it('counts a reservation older than retry_after as a waiting job', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    reserveJobs((int) config('queue.connections.database.retry_after') + 1);

    app(MailQueuePurge::class)->forgetRecoveryLinks($target->id);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(accountMailEntries($target))->toBe([['mail.account_withdrawn', 'recovery_invitation', 'email_changed']]);
});

it('records each waiting mail that is taken out of the queue', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    Mail::mailer('array')->to('old@example.invalid')->queue((new RecoveryInvitationMail('https://example.invalid/r', 'tomorrow', 'Tesserarr', 'jane'))->forAccount($target->id));
    Mail::mailer('array')->to('new@example.invalid')->queue((new ConfirmEmailMail('https://example.invalid/c', 60, 'jane'))->forAccount($target->id));

    app(MailQueuePurge::class)->forgetRecoveryLinks($target->id);
    expect(accountMailEntries($target))->toBe([['mail.account_withdrawn', 'recovery_invitation', 'email_changed']]);

    app(MailQueuePurge::class)->forget($target->id, []);
    expect(accountMailEntries($target))->toBe([
        ['mail.account_withdrawn', 'recovery_invitation', 'email_changed'],
        ['mail.account_withdrawn', 'confirm_email', 'account_removed'],
    ])->and(DB::table('jobs')->count())->toBe(0);
});

// The queue gives a job up before its middleware runs when the attempts are used up: the store of failed jobs would
// keep the address and the link (ADR-0025).
it('keeps no failed job of a mail that no longer holds, whose attempts are used up', function (string $change) {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    reserveJobs();

    if ($change === 'account removed') {
        DB::table('users')->where('id', $target->id)->delete();
        app(MailQueuePurge::class)->forget($target->id, ['old@example.invalid']);
    } else {
        app(OpenLinks::class)->revoke(app(OpenLinks::class)->recoveryFor($target->id), Actor::cli('test'), 'email_changed');
        app(MailQueuePurge::class)->forgetRecoveryLinks($target->id);
    }
    DB::table('jobs')->update(['attempts' => 3, 'reserved_at' => now()->timestamp - 3600]);
    workMailQueue();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(sentAddresses())->toBe([]);
})->with(['account removed', 'link revoked']);

it('keeps the failed job of a mail that still holds', function () {
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    recoveryLinkFor($target);
    DB::table('jobs')->update(['attempts' => 3]);
    workMailQueue();

    expect(DB::table('failed_jobs')->count())->toBe(1);
});

// A mail without an account (an invitation) has nobody the worker could ask for: it stays discarded.
it('neither sends nor stores again a mail that was taken out while a worker held it', function (int $attempts) {
    $target = User::factory()->create();
    Mail::to('old@example.invalid')->queue(new InvitationMail('https://example.invalid/i', 'tomorrow', 'Tesserarr'));
    reserveJobs();
    $held = (array) DB::table('jobs')->first();

    app(MailQueuePurge::class)->forget($target->id, ['old@example.invalid']);
    expect(DB::table('jobs')->count())->toBe(0);

    // What releasing the job does: the worker puts it back.
    DB::table('jobs')->insert(array_merge($held, ['id' => $held['id'] + 1, 'reserved_at' => null, 'attempts' => $attempts, 'available_at' => now()->timestamp]));
    workMailQueue();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(sentAddresses())->toBe([]);
})->with(['another attempt' => 1, 'attempts used up' => 3]);
