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
use App\Mail\KeyCheck;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\Mail\TestKeys;

/*
| The notice about a recovery link (ADR-0030): its job is written in the
| transaction of the link, the worker checks the key and sends it, and the
| audit log says how it ended. Real queue, real worker.
*/

beforeEach(function () {
    (new RolesSeeder)->run();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    config(['mail.default' => 'array', 'queue.default' => 'database']);
});

/** A recovery link for an account with a confirmed address and the stored $key; returns the account. */
function noticedRecovery(?string $key): User
{
    $operator = User::factory()->operator()->create();
    $target = User::factory()->withConfirmedEmail('sam@example.invalid')->create();
    if ($key !== null) {
        $target->forceFill(['pgp_public_key' => trim($key)])->save();
    }
    app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);

    return $target;
}

/** One job of the queue, as the worker of docker/entrypoint.sh takes it; delayed attempts are made due first. */
function workNotice(): void
{
    DB::table('jobs')->update(['available_at' => now()->timestamp, 'reserved_at' => null]);
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
}

/** @return list<array{string, array<string, mixed>}> the entries about the notice */
function noticeEntries(): array
{
    return AuditEntry::query()
        ->whereIn('action', [AuditAction::AccountMailSent->value, AuditAction::AccountMailFailed->value, AuditAction::MailWithheldNoKey->value])
        ->get()->map(fn (AuditEntry $entry) => [(string) $entry->getRawOriginal('action'), (array) $entry->context])->values()->all();
}

function sentNotices(): int
{
    return app('mailer')->getSymfonyTransport()->messages()->count();
}

it('stores the job with the link: nothing that happens after the commit can lose the notice', function () {
    $died = false;
    try {
        DB::transaction(function () {
            // Registered in a transaction of its own before the link is made, so it runs before anything that waits
            // for the commit on behalf of the link: the process ends there.
            DB::transaction(fn () => DB::afterCommit(fn () => throw new RuntimeException('the process ends right after the commit')));
            noticedRecovery(TestKeys::pair()[0]);
        });
    } catch (RuntimeException) {
        $died = true;
    }

    expect($died)->toBeTrue()->and(DB::table('jobs')->count())->toBe(1)->and(sentNotices())->toBe(0);

    workNotice();

    expect(sentNotices())->toBe(1)->and(noticeEntries())->toBe([['mail.account_sent', ['kind' => 'recovery_link_issued']]]);
});

it('keeps no job for a link that was rolled back', function () {
    try {
        DB::transaction(function () {
            noticedRecovery(null);
            throw new RuntimeException('the change around the link fails');
        });
    } catch (RuntimeException) {
    }

    expect(Invitation::query()->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(0)->and(noticeEntries())->toBe([]);
});

it('checks no key while the link is made', function () {
    app()->instance(KeyCheck::class, new KeyCheck(script: '/nonexistent'));
    noticedRecovery(TestKeys::pair()[0]);

    expect(DB::table('jobs')->count())->toBe(1)->and(noticeEntries())->toBe([]);
});

it('says why the notice was withheld', function (Closure $arrange, ?string $key, string $reason) {
    $arrange();
    noticedRecovery($key === null ? null : TestKeys::pair($key)[0]);
    workNotice();

    expect(sentNotices())->toBe(0)
        ->and(noticeEntries())->toEqual([['mail.withheld_no_key', ['kind' => 'recovery_link_issued', 'reason' => $reason, 'when' => 'sending']]])
        ->and(DB::table('jobs')->count())->toBe(0);
})->with([
    'no key and the policy withholds' => [fn () => app(Settings::class)->set(WithoutKeyPolicy::SETTING, 'withhold', Actor::cli('test')), null, 'withhold'],
    'an expired key' => [fn () => null, 'expired', 'expired'],
    'a revoked key' => [fn () => null, 'revoked', 'revoked'],
]);

it('says that the notice was sent, without a key too', function () {
    noticedRecovery(null);
    workNotice();

    expect(sentNotices())->toBe(1)->and(noticeEntries())->toBe([['mail.account_sent', ['kind' => 'recovery_link_issued']]]);
});

it('says that the queue gave the notice up when the check never ended, and that nothing went out', function () {
    noticedRecovery(TestKeys::pair()[0]);
    app()->instance(KeyCheck::class, new KeyCheck(script: '/nonexistent'));

    workNotice();
    workNotice();
    expect(noticeEntries())->toBe([]);
    workNotice();

    expect(sentNotices())->toBe(0)->and(noticeEntries())->toBe([['mail.account_failed', ['kind' => 'recovery_link_issued', 'reason' => 'key_check']]]);
});

it('says right away when there is nothing to send the notice to', function (Closure $arrange, string $reason) {
    $operator = User::factory()->operator()->create();
    $target = User::factory()->create();
    if ($reason === 'no_transport') {
        $target = User::factory()->withConfirmedEmail('sam@example.invalid')->create();
    }
    $arrange();
    app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);

    expect(noticeEntries())->toBe([['mail.account_failed', ['kind' => 'recovery_link_issued', 'reason' => $reason]]])->and(DB::table('jobs')->count())->toBe(0);
})->with([
    'no confirmed address' => [fn () => null, 'no_address'],
    'no mail account' => [fn () => config(['mail.default' => 'log']), 'no_transport'],
]);

/** An operator changes the confirmed address of an account that has a key; returns both. */
function changedAddress(Closure $before, bool $key = true): array
{
    $operator = User::factory()->operator()->create();
    $target = User::factory()->withConfirmedEmail('old@example.invalid')->create();
    if ($key) {
        $target->forceFill(['pgp_public_key' => trim(TestKeys::pair()[0])])->save();
    }
    test()->actingAs($operator);
    $before($operator, $target);
    app(EmailConfirmation::class)->request($target, 'new@example.invalid', Actor::user($operator));

    return [$operator, $target];
}

/** @return list<string> who the sent mails went to */
function mailedTo(): array
{
    return app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress())->sort()->values()->all();
}

it('queues and sends every security mail while the key check place of the account is taken', function () {
    [$operator, $target] = changedAddress(function (User $operator, User $target): void {
        Cache::lock("pgp-key-check:account:{$operator->id}", 60)->get();
        Cache::lock("pgp-key-check:account:{$target->id}", 60)->get();
    });
    app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);

    expect(DB::table('jobs')->count())->toBe(3);
    foreach (range(1, 3) as $ignored) {
        workNotice();
    }

    expect(mailedTo())->toBe(['new@example.invalid', 'old@example.invalid', 'old@example.invalid']);
});

it('queues the notice to the old address together with the link to the new one', function () {
    try {
        DB::transaction(function () {
            DB::transaction(fn () => DB::afterCommit(fn () => throw new RuntimeException('the process ends right after the commit')));
            // Without a key: a key is never checked inside the transaction this test opens.
            changedAddress(fn () => null, key: false);
        });
    } catch (RuntimeException) {
    }
    // Both are stored with the change, the notice first.
    expect(DB::table('jobs')->count())->toBe(2);
    workNotice();

    expect(mailedTo())->toBe(['old@example.invalid']);
});

it('keeps neither mail of an address change that was rolled back', function () {
    try {
        DB::transaction(function () {
            // Without a key: a key is never checked inside the transaction this test opens.
            changedAddress(fn () => null, key: false);
            throw new RuntimeException('the change around it fails');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);
});
