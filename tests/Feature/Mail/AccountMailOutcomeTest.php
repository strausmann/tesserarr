<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\RecordsMailOutcome;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\AccountEmailState;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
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
        expect((new ReflectionMethod($class, 'failed'))->getFileName())->toBe($trait, "$class::failed()")
            ->and(basename((string) (new ReflectionMethod($class, 'send'))->getFileName()))->toBe('TranslatesDeliveryFailures.php', "$class::send()");
    }
});

/** @return list<array{string, string, ?string}> action, kind and reason of the entries about mails to $user */
function accountMailEntries(User $user): array
{
    return AuditEntry::query()
        ->whereIn('action', [AuditAction::AccountMailSent->value, AuditAction::AccountMailFailed->value, AuditAction::MailWithheldNoKey->value])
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
    return AccountEmailState::of($user->fresh() ?? $user, app(AccountEmailPolicy::class))['undelivered'];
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
