<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\Identity;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\FailWithoutRetry;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\MailDelivery;
use App\Mail\MailDeliveryFailed;
use App\Mail\SignInPausedMail;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
| Mail that still waits for a removed account (ADR-0025): it is taken out of
| the queue with the account, a job already taken by a worker is dropped, and
| no plain address stays in failed_jobs.
*/

beforeEach(function () {
    config(['queue.default' => 'database']);
});

function removeAccount(User $target): void
{
    $operator = User::factory()->operator()->create();
    test()->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::RemoveAccount))
        ->deleteJson("/users/{$target->id}")->assertOk();
}

function queuedMails(string $table = 'jobs'): int
{
    return DB::table($table)->count();
}

/** Copies the queued jobs to failed_jobs, as a delivery that failed for good would leave them. */
function failQueued(string $exception = 'boom'): void
{
    foreach (DB::table('jobs')->get() as $job) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $job->queue, 'payload' => $job->payload, 'exception' => $exception,
        ]);
    }
    DB::table('jobs')->delete();
}

it('takes the queued mail of a removed account out of the queue, and leaves the mail of others', function () {
    $anna = User::factory()->withRole(Roles::USER)->withConfirmedEmail('anna@example.org')->create(['username' => 'anna']);
    $bob = User::factory()->withRole(Roles::USER)->withConfirmedEmail('bob@example.org')->create(['username' => 'bob']);
    Mail::to('anna@example.org')->queue((new SignInPausedMail('anna', '12:00'))->forAccount($anna->id));
    Mail::to('bob@example.org')->queue((new SignInPausedMail('bob', '12:00'))->forAccount($bob->id));
    // For her by address only, as an invitation mail is.
    Mail::to('anna@example.org')->queue(new InvitationMail('https://t.example/invite#x', 'soon', 'T'));
    expect(queuedMails())->toBe(3);

    removeAccount($anna);

    expect(queuedMails())->toBe(1);
});

it('looks for the mail where the installation keeps its queue (DB_QUEUE_TABLE and the table of failed jobs)', function () {
    DB::statement('create table queued_elsewhere (like jobs including all)');
    DB::statement('create table failed_elsewhere (like failed_jobs including all)');
    config(['queue.connections.database.table' => 'queued_elsewhere', 'queue.failed.table' => 'failed_elsewhere']);
    $anna = User::factory()->withRole(Roles::USER)->withConfirmedEmail('anna@example.org')->create(['username' => 'anna']);
    Mail::to('anna@example.org')->queue(new InvitationMail('https://t.example/invite#x', 'soon', 'T'));
    DB::table('failed_elsewhere')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{"data":{}}',
        'exception' => 'Symfony: Email "anna@example.org" does not comply with addr-spec',
    ]);
    expect(queuedMails('queued_elsewhere'))->toBe(1);

    removeAccount($anna);

    expect(queuedMails('queued_elsewhere'))->toBe(0)->and(queuedMails('failed_elsewhere'))->toBe(0);
});

it('takes mail to an address the account had at a provider out of the queue', function () {
    $anna = User::factory()->withRole(Roles::USER)->create(['username' => 'anna']);
    Identity::create(['user_id' => $anna->id, 'method' => 'oidc', 'provider_key' => 'oidc:1', 'subject' => 's', 'email' => 'anna@idp.example.net']);
    Mail::to('Anna@idp.example.net')->queue(new InvitationMail('https://t.example/invite#x', 'soon', 'T'));

    removeAccount($anna);

    expect(queuedMails())->toBe(0);
});

it('takes failed mail of a removed account out of failed_jobs, by payload and by the text of the failure', function () {
    $anna = User::factory()->withRole(Roles::USER)->withConfirmedEmail('anna@example.org')->create(['username' => 'anna']);
    Mail::to('anna@example.org')->queue((new SignInPausedMail('anna', '12:00'))->forAccount($anna->id));
    failQueued();
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{"data":{}}',
        'exception' => 'Symfony: Email "Anna@example.org" does not comply with addr-spec',
    ]);

    removeAccount($anna);

    expect(queuedMails('failed_jobs'))->toBe(0);
});

it('sends no recovery invitation for an account removed between issuing and mailing, also to a given address', function () {
    config(['mail.default' => 'smtp']);
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create(['username' => 'anna']);
    $by = Actor::user($operator);
    $issued = app(InvitationService::class)->issue($by, InvitationKind::Recovery, $anna);
    removeAccount($anna);

    $delivery = app(InvitationMailer::class)->send($issued, 'elsewhere@example.org', null, $by);

    expect($delivery)->toBe(MailDelivery::None)->and(queuedMails())->toBe(0);
});

it('binds a recovery invitation mail to its account, whatever address it goes to', function () {
    config(['mail.default' => 'smtp']);
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create(['username' => 'anna']);
    $by = Actor::user($operator);
    $issued = app(InvitationService::class)->issue($by, InvitationKind::Recovery, $anna);
    app(InvitationMailer::class)->send($issued, 'elsewhere@example.org', null, $by);
    expect(queuedMails())->toBe(1);

    removeAccount($anna);

    expect(queuedMails())->toBe(0);
});

it('drops a mail whose account is gone instead of sending it, also one that a worker holds already', function () {
    Mail::fake();
    $job = new SendQueuedMailable((new SignInPausedMail('anna', '12:00'))->forAccount(999999)->to('anna@example.org'));
    $sent = false;

    (new FailWithoutRetry)->handle($job, function () use (&$sent) {
        $sent = true;
    });

    expect($sent)->toBeFalse();
});

it('sends a mail whose account still exists', function () {
    $anna = User::factory()->create();
    $job = new SendQueuedMailable((new SignInPausedMail('anna', '12:00'))->forAccount($anna->id)->to('anna@example.org'));
    $sent = false;

    (new FailWithoutRetry)->handle($job, function () use (&$sent) {
        $sent = true;
    });

    expect($sent)->toBeTrue();
});

it('drops a failure that happens after the account was removed, without retry and without a row', function () {
    $anna = User::factory()->create();
    $job = new SendQueuedMailable((new SignInPausedMail('anna', '12:00'))->forAccount($anna->id)->to('anna@example.org'));

    (new FailWithoutRetry)->handle($job, function () use ($anna) {
        $anna->delete();
        throw new RuntimeException('550 anna@example.org rejected');
    });
})->throwsNoExceptions();

it('replaces a failure that names an address, so failed_jobs keeps none in plain text', function () {
    $job = new SendQueuedMailable((new SignInPausedMail('anna', '12:00'))->to('anna@example.org'));

    $thrown = null;
    try {
        (new FailWithoutRetry)->handle($job, fn () => throw new InvalidArgumentException('Email "anna@example.org" is not valid'));
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(MailDeliveryFailed::class)
        ->and((string) $thrown)->not->toContain('anna@example.org');
});

it('lets a failure without an address through as it is', function () {
    $job = new SendQueuedMailable((new SignInPausedMail('anna', '12:00'))->to('anna@example.org'));
    $failure = new LogicException('the key is expired');

    expect(fn () => (new FailWithoutRetry)->handle($job, fn () => throw $failure))->toThrow(LogicException::class);
});

it('names the account in every queued mail that is for one', function () {
    $paths = [
        'app/Privacy/EmailConfirmation.php' => 2,
        'app/Identity/SignInPausedNotice.php' => 1,
        'app/Http/Controllers/Account/ConfirmationController.php' => 2,
        'app/Identity/Oidc/OidcSignIn.php' => 1,
        'app/Mail/InvitationMailer.php' => 1,
        'app/Invitations/RecoveryNotice.php' => 1,
        'app/Invitations/RecoveryUsedNotice.php' => 1,
        'app/Identity/RecoveryRejectedNotice.php' => 1,
    ];
    $queued = 0;
    foreach ($paths as $path => $expected) {
        expect(substr_count((string) file_get_contents(base_path($path)), '->forAccount('))->toBe($expected, $path);
        $queued += $expected;
    }
    // A new place that queues mail adds itself here and names the account.
    $sites = 0;
    foreach (new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())), '/\.php$/') as $file) {
        $sites += preg_match_all('/(?:->mail|->outgoing|OutgoingMail::class\))->queue(?:Within)?\(/', (string) file_get_contents((string) $file));
    }
    expect($sites)->toBe($queued);
});
