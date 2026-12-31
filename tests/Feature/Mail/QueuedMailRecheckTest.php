<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\RecipientKey;
use App\Mail\RecoveryInvitationMail;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\TestKeys;

/*
| A mail queued while an account had no PGP key is judged again when it is sent
| (ADR-0030): what applies then counts, not what applied when it was queued.
*/

beforeEach(function () {
    config(['mail.default' => 'array', 'queue.default' => 'database']);
    Mail::purge('array');
});

function queueRecovery(?User $account): void
{
    $mail = new RecoveryInvitationMail('https://tesserarr.example.org/recover/token-of-the-test', 'soon', 'Test', 'sam');
    if ($account !== null) {
        $mail->forAccount($account->id);
    }
    Mail::to('sam@example.invalid')->queue($mail);
}

/** @return list<string> */
function sentBodies(): array
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1])->run();

    return Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(static fn ($message): string => $message->getOriginalMessage()->toString())->values()->all();
}

function refusals(): int
{
    return AuditEntry::query()->where('action', AuditAction::MailWithheldNoKey->value)->count();
}

function withholdNow(): void
{
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::Withhold->value, Actor::console());
}

function storeKeyOf(User $user, string $armored): void
{
    $user->forceFill(['pgp_public_key' => trim($armored), 'pgp_key_facts' => json_encode(RecipientKey::factsOf($armored)?->toArray())])->save();
}

it('sends the queued mail as it is while nothing changed', function () {
    queueRecovery(User::factory()->create());

    expect(sentBodies())->toHaveCount(1)->and(refusals())->toBe(0);
});

it('does not send a queued unencrypted mail once mail without a key is withheld', function (bool $account) {
    queueRecovery($account ? User::factory()->create() : null);
    withholdNow();

    expect(sentBodies())->toBe([])->and(refusals())->toBe(1);
})->with(['to an account' => [true], 'to somebody without an account' => [false]]);

it('encrypts a queued mail to the key the account stored since', function (bool $withheld) {
    $user = User::factory()->create();
    queueRecovery($user);
    [$public] = TestKeys::pair();
    storeKeyOf($user, $public);
    if ($withheld) {
        withholdNow();
    }

    $sent = sentBodies();

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('multipart/encrypted')->toContain('BEGIN PGP MESSAGE')->not->toContain('token-of-the-test');
})->with(['sent without a key' => [false], 'withheld without one' => [true]]);

it('drops a queued mail when the key stored since cannot encrypt', function () {
    $user = User::factory()->create();
    queueRecovery($user);
    [$public] = TestKeys::pair('expired');
    $user->forceFill(['pgp_public_key' => trim($public)])->save();

    expect(sentBodies())->toBe([])->and(refusals())->toBe(1);
});
