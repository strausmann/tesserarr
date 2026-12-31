<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Mail\ConfirmEmailMail;
use App\Mail\KeyCheck;
use App\Mail\KeyCheckFailed;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\TestKeys;

/*
| The own address with a stored key: each request checks that key in one of the three slots (KeyCheck). An account
| has one check at a time, and every request, also one that sends the link again, counts on the ten an hour of
| EmailConfirmation before anything is checked.
*/

beforeEach(function () {
    Mail::fake();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    [$public] = TestKeys::pair();
    $this->public = $public;
    $this->user = User::factory()->create();
    $this->user->forceFill(['pgp_public_key' => trim($public)])->save();
});

/** A KeyCheck that says the key is fine and notes each run in a file; returns the count of runs. */
function countedChecks(): Closure
{
    $log = (string) tempnam(sys_get_temp_dir(), 'checks-');
    $script = (string) tempnam(sys_get_temp_dir(), 'check-');
    file_put_contents($script, '<?php file_put_contents('.var_export($log, true).', "x", FILE_APPEND);'
        .' echo json_encode(["facts" => ["reason" => null, "fingerprint" => "AB"]]);');
    register_shutdown_function(static function () use ($log, $script): void {
        @unlink($log);
        @unlink($script);
    });
    app()->instance(KeyCheck::class, new KeyCheck(script: $script));

    return function () use ($log): int {
        clearstatcache();

        return (int) filesize($log);
    };
}

it('counts a link sent again on the same ten an hour, and checks no key once they are used up', function () {
    $checks = countedChecks();
    $this->actingAs($this->user)->from('/account')->put('/account/email', ['email' => 'sam@example.invalid'])->assertSessionHasNoErrors();
    foreach (range(2, EmailConfirmation::CHECKS_PER_HOUR) as $ignored) {
        $this->from('/account')->post('/account/email/resend')->assertSessionHasNoErrors();
    }
    expect($checks())->toBe(EmailConfirmation::CHECKS_PER_HOUR);

    $this->from('/account')->post('/account/email/resend')->assertSessionHasErrors('email');

    expect($checks())->toBe(EmailConfirmation::CHECKS_PER_HOUR);
    Mail::assertQueuedCount(EmailConfirmation::CHECKS_PER_HOUR);
});

it('answers that a check is running already, checks nothing and sends nothing', function () {
    $checks = countedChecks();
    $this->actingAs($this->user)->from('/account')->put('/account/email', ['email' => 'sam@example.invalid'])->assertSessionHasNoErrors();
    Cache::lock("pgp-key-check:account:{$this->user->id}", 60)->get();

    $this->from('/account')->post('/account/email/resend')->assertSessionHasErrors(['email' => __('account.email.check_running')]);
    $this->from('/account')->put('/account/email', ['email' => 'kim@example.invalid'])->assertSessionHasErrors(['email' => __('account.email.check_running')]);
    $this->withSession(confirmedFor($this->user, SecurityAction::PgpKey))->from('/account')->put('/account/pgp-key', ['pgp_public_key' => $this->public])
        ->assertSessionHasErrors(['pgp_public_key' => __('pgp.invalid.running')]);

    expect($checks())->toBe(1);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(ConfirmEmailMail::class, fn (ConfirmEmailMail $mail) => $mail->hasTo('sam@example.invalid'));
});

it('lets the next request through once the check of the account has ended, and never waits for another account', function () {
    countedChecks();
    $other = User::factory()->create();
    Cache::lock("pgp-key-check:account:{$other->id}", 60)->get();

    foreach (['sam@example.invalid', 'kim@example.invalid'] as $email) {
        $this->actingAs($this->user)->from('/account')->put('/account/email', ['email' => $email])->assertSessionHasNoErrors();
    }
});

it('counts the sealing of a mail as the check of the account', function () {
    $this->actingAs($this->user);
    $lock = Cache::lock("pgp-key-check:account:{$this->user->id}", 60);
    $lock->get();

    expect(fn () => app(KeyCheck::class)->seal(trim($this->public), 'hello'))->toThrow(fn (KeyCheckFailed $e) => expect($e->running)->toBeTrue());

    $lock->release();
    expect(app(KeyCheck::class)->seal(trim($this->public), 'hello'))->toContain('BEGIN PGP MESSAGE')
        // Given back after the seal.
        ->and(Cache::lock("pgp-key-check:account:{$this->user->id}", 60)->get())->toBeTrue();
});
