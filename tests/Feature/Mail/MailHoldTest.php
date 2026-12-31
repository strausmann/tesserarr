<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\ConfirmEmailMail;
use App\Mail\MailSetup;
use App\Mail\MailSetupFailed;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| Mail held back after a restore (ADR-0034): the owner and the operator can see
| it, and the owner can choose to go on without a key.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create();
    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => now()]);
    $this->user->refresh();
});

function releases(): int
{
    return AuditEntry::query()->where('action', AuditAction::PgpHoldReleased->value)->count();
}

it('tells owner and operator the same about what the instance keeps back anyway', function (WithoutKeyPolicy $policy, string $kept) {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());
    $operator = User::factory()->operator()->create();

    $this->actingAs($this->user)->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold.kept', $kept));
    $this->actingAs($operator)->get('/users/'.$this->user->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold.kept', $kept));

    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);
    $this->actingAs($this->user->refresh())->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold', null));
    $this->actingAs($operator)->get('/users/'.$this->user->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold', null));
})->with([[WithoutKeyPolicy::SendPlain, 'nothing'], [WithoutKeyPolicy::Withhold, 'links']]);

it('says "everything is kept back" exactly when going on without a key would let no mail out', function (WithoutKeyPolicy $policy) {
    // Ties what the pages say to what the mail code does: a rule that widens `withhold` turns this red.
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::console());
    $kept = WithoutKeyPolicy::keptBack(app(Settings::class));
    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);

    rescue(fn () => app(EmailConfirmation::class)->request($this->user->refresh(), 'sam@example.invalid', Actor::user($this->user)), report: false);

    expect(Mail::queued(ConfirmEmailMail::class)->isEmpty())->toBe($kept === 'everything');
})->with([WithoutKeyPolicy::SendPlain, WithoutKeyPolicy::Withhold]);

it('lets the owner go on without a key, after a fresh confirmation', function () {
    $this->actingAs($this->user)->delete('/account/pgp-key/hold');
    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeTrue()->and(releases())->toBe(0);

    $this->actingAs($this->user)->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();

    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeFalse()->and(releases())->toBe(1);

    // Nothing held, nothing to release or to log.
    $this->actingAs($this->user->refresh())->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();
    expect(releases())->toBe(1);
});

it('names the hold, not a broken key, when the test mail is refused', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $operator = User::factory()->operator()->withConfirmedEmail('owner@example.invalid')->create();
    DB::table('users')->where('id', $operator->id)->update(['mail_held_at' => now()]);

    expect(fn () => app(MailSetup::class)->sendTest($operator->refresh(), Actor::user($operator)))
        ->toThrow(fn (MailSetupFailed $failed) => expect($failed->reason)->toBe('held'));
    expect(trans('mail.error.held'))->not->toBe('mail.error.held')
        ->and(trans('mail.error.held', locale: 'de'))->not->toBe('mail.error.held');
    Mail::assertNothingSent();
});

it('does not tell the console that a mail was sent when it is held back', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();
    DB::table('users')->where('id', $owner->id)->update(['mail_held_at' => now()]);

    $this->artisan('tesserarr:invite:recovery', ['username' => $owner->username, '--mail' => true])
        ->expectsOutputToContain('mail without one is withheld')
        ->doesntExpectOutputToContain('queued for mail')
        ->assertSuccessful();
    Mail::assertNothingQueued();
});
