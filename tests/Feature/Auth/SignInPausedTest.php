<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Identity\AccountThrottle;
use App\Mail\SignInPausedMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\Mail\SmtpSink;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\readySmtpAccount;

/*
| The holder learns that the password sign-in of the account paused (task 11,
| operator decision 01.12.2026): once per hour window an audit entry and,
| with a confirmed address, a mail through the queue, PGP when the account
| has a key. The answer to the sign-in is the same as for any failure.
*/

// The account limit counts in fixed hourly windows (AccountThrottle): a test
// that ran across hh:00 split its attempts over two windows and never paused
// (review round 1, M1). Each test starts at ten past a full hour, time frozen.
beforeEach(fn () => $this->travelTo(now()->startOfHour()->addMinutes(10)));

function signInFrom(string $login, string $password, string $ip): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('login.store'), ['login' => $login, 'password' => $password]);
}

/**
 * $n failed attempts on the account from different addresses, by its two
 * names in turn (each typed name has its own visible limit of 20 an hour).
 *
 * @param  list<string>  $names
 */
function failAttempts(int $n, array $names = ['sam', 'sam@example.org'], int $from = 1): void
{
    foreach (range($from, $from + $n - 1) as $i) {
        signInFrom($names[$i % count($names)], 'wrong', "198.51.100.{$i}")->assertStatus(302);
    }
}

function pausedEntries(): int
{
    return AuditEntry::query()->where('action', 'user.sign_in_paused')->count();
}

it('tells the holder once per window when the hour is used up, with an answer like any failure', function () {
    Mail::fake();
    User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);

    failAttempts(AccountThrottle::PER_HOUR - 2);
    $before = signInFrom('sam', 'wrong', '198.51.100.200');
    Mail::assertNothingQueued();
    $reached = signInFrom('sam@example.org', 'wrong', '198.51.100.201');

    // The attempt that pauses the account answers like the one before it.
    expect($reached->status())->toBe($before->status())
        ->and(session('errors.default.messages'))->toEqual(['login' => [__('auth.failed')]]);
    Mail::assertQueued(SignInPausedMail::class, 1);
    Mail::assertQueued(SignInPausedMail::class, fn (SignInPausedMail $mail) => $mail->hasTo('sam@example.org')
        && preg_match('/^\d{2}:\d{2}$/', $mail->until) === 1);
    expect(pausedEntries())->toBe(1);

    // More attempts in the same window: no further mail, no further entry.
    failAttempts(3, from: 210);
    Mail::assertQueued(SignInPausedMail::class, 1);
    expect(pausedEntries())->toBe(1);

    // The next window may tell again.
    $this->travel(1)->hours();
    failAttempts(AccountThrottle::PER_HOUR, from: 220);
    Mail::assertQueued(SignInPausedMail::class, 2);
});

it('writes only the audit entry for an account without a confirmed address', function () {
    Mail::fake();
    User::factory()->create(['username' => 'sam']);

    failAttempts(AccountThrottle::PER_HOUR, ['sam']);

    Mail::assertNothingQueued();
    expect(pausedEntries())->toBe(1);
});

it('sends the notice encrypted to the key of the account', function () {
    config(['mail.default' => 'tesserarr', 'queue.default' => 'database']);
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    [$public] = TestKeys::pair();
    $user = User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);
    $user->forceFill(['pgp_public_key' => trim($public), 'pgp_fingerprint' => 'EXAMPLE'])->save();

    failAttempts(AccountThrottle::PER_HOUR);
    expect(DB::table('jobs')->count())->toBe(1);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);
    $received = (string) $sink->received();
    $sink->stop();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and($received)->toContain('multipart/encrypted')->toContain('BEGIN PGP MESSAGE')
        ->not->toContain('passkey');
});

// Follow-up #208 (2): an account without a passkey is not told that a passkey still works.
it('mentions the passkey only to an account that has one', function () {
    Mail::fake();
    $sam = User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);

    failAttempts(AccountThrottle::PER_HOUR);
    Mail::assertQueued(SignInPausedMail::class, fn (SignInPausedMail $mail) => ! str_contains($mail->render(), 'passkey'));

    $sam->passkeys()->forceCreate(['user_id' => $sam->id, 'name' => 'Phone', 'credential_id' => 'phone-sam', 'credential' => []]);
    $this->travel(1)->hours();
    failAttempts(AccountThrottle::PER_HOUR, from: 100);
    Mail::assertQueued(SignInPausedMail::class, fn (SignInPausedMail $mail) => str_contains($mail->render(), 'passkey'));
});
