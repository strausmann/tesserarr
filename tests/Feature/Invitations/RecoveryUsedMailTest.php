<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\KeyCheck;
use App\Mail\MailQueuePurge;
use App\Mail\RecoveryUsedMail;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\TestKeys;

/*
| The mail about a used recovery link (ADR-0037): written in the transaction of the redemption, to where the holder
| was reached before it, judged and sent by the worker.
*/

beforeEach(function () {
    (new RolesSeeder)->run();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    config(['mail.default' => 'array', 'queue.default' => 'database']);
});

/** An account with a confirmed address and a recovery link for it, the mail about the link already gone. */
function linkFor(?string $key = null): array
{
    $operator = User::factory()->operator()->create();
    $target = User::factory()->withConfirmedEmail('sam@example.invalid')->create(['username' => 'sam']);
    if ($key !== null) {
        $target->forceFill(['pgp_public_key' => trim($key)])->save();
    }
    $link = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);
    DB::table('jobs')->delete();

    return [$target, $link->plainToken];
}

function useLink(string $token): void
{
    app(InvitationService::class)->redeem($token, new IdentityClaim(LoginMethod::Plex, 'plex', 'new-device', 'sam'), '192.0.2.1');
}

function workAll(): void
{
    foreach (range(1, DB::table('jobs')->count()) as $ignored) {
        test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
    }
}

function sentMails(): array
{
    return app('mailer')->getSymfonyTransport()->messages()->all();
}

/** @return list<array{string, array<string, mixed>}> */
function usedEntries(): array
{
    return AuditEntry::query()
        ->whereIn('action', [AuditAction::AccountMailSent->value, AuditAction::AccountMailFailed->value, AuditAction::MailWithheldNoKey->value, AuditAction::AccountMailWithdrawn->value])
        ->orderBy('id')->get()->filter(fn (AuditEntry $entry) => ($entry->context['kind'] ?? null) === 'recovery_used')
        ->map(fn (AuditEntry $entry) => [(string) $entry->getRawOriginal('action'), (array) $entry->context])->values()->all();
}

it('tells the confirmed address when the link was used and what it set up, without a link', function () {
    [, $token] = linkFor();

    useLink($token);
    workAll();

    $mail = sentMails()[0]->getOriginalMessage();
    expect(sentMails())->toHaveCount(1)
        ->and($mail->getTo()[0]->getAddress())->toBe('sam@example.invalid')
        ->and($mail->getTextBody())->toContain('Plex')->toContain((string) now()->year)->not->toContain('http')
        ->and(usedEntries())->toBe([['mail.account_sent', ['kind' => 'recovery_used']]]);
});

it('stores the job with the redemption, and no job for one that is rolled back', function () {
    [, $token] = linkFor();

    try {
        DB::transaction(function () use ($token) {
            useLink($token);
            expect(DB::table('jobs')->count())->toBe(1);
            throw new RuntimeException('the redemption fails');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0)->and(usedEntries())->toBe([]);
});

it('checks no key while the link is used', function () {
    [, $token] = linkFor(TestKeys::pair()[0]);
    app()->instance(KeyCheck::class, new KeyCheck(script: '/nonexistent'));

    useLink($token);

    expect(DB::table('jobs')->count())->toBe(1);
});

it('stays in the queue when a change of the address withdraws the recovery links', function () {
    [$target, $token] = linkFor();
    useLink($token);

    // What confirming another address does with the waiting mail (EmailConfirmation::confirm).
    app(MailQueuePurge::class)->forgetRecoveryLinks($target->id);
    $target->forceFill(['email' => null, 'email_bidx' => null, 'email_confirmed_at' => null])->save();
    workAll();

    expect(sentMails())->toHaveCount(1)
        ->and(sentMails()[0]->getEnvelope()->getRecipients()[0]->getAddress())->toBe('sam@example.invalid');
});

it('is never sealed with a key stored after the link was used', function () {
    [$target, $token] = linkFor();
    useLink($token);
    $target->fresh()?->forceFill(['pgp_public_key' => trim(TestKeys::pair()[0])])->save();
    workAll();

    expect(sentMails())->toHaveCount(1)
        ->and($target->fresh()?->pgp_public_key)->not->toBeNull()
        ->and((string) sentMails()[0]->getOriginalMessage()->toString())->not->toContain('BEGIN PGP MESSAGE');
});

it('is sealed with the key of before, also when that key was removed since', function () {
    [$target, $token] = linkFor(TestKeys::pair()[0]);
    useLink($token);
    $target->fresh()?->forceFill(['pgp_public_key' => null])->save();
    workAll();

    expect((string) sentMails()[0]->getOriginalMessage()->toString())->toContain('BEGIN PGP MESSAGE');
});

it('says why it did not go out', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, 'withhold', Actor::cli('test'));
    [, $token] = linkFor();

    useLink($token);
    workAll();

    expect(sentMails())->toBe([])->and(usedEntries())->toEqual([['mail.withheld_no_key', ['kind' => 'recovery_used', 'reason' => 'withhold', 'when' => 'sending']]]);
});

it('says right away when there is no confirmed address', function () {
    Mail::fake();
    $operator = User::factory()->operator()->create();
    $target = User::factory()->create(['username' => 'sam']);
    $link = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);

    useLink($link->plainToken);

    Mail::assertNotQueued(RecoveryUsedMail::class);
    expect(usedEntries())->toBe([['mail.account_failed', ['kind' => 'recovery_used', 'reason' => 'no_address']]]);
});

it('shows the operator that the link was used, also with a way the account already had', function (bool $known) {
    [$target, $token] = linkFor();
    if ($known) {
        $target->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'new-device', 'email' => null]);
    }
    useLink($token);
    workAll();
    expect(sentMails())->toHaveCount(1);

    $this->actingAs(User::factory()->operator()->create())->get("/users/{$target->id}")
        ->assertOk()->assertInertia(fn ($page) => $page->whereNot('account.recovered_at', null));
})->with([false, true]);
