<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Catalog\Grant;
use App\Connections\ConnectionKind;
use App\Invitations\InvitationService;
use App\MediaShares\MediaShare;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use App\Setup\SetupChecklist;
use App\Setup\SetupState;
use App\Setup\SetupStep;
use App\Setup\StepNotSkippable;
use Illuminate\Support\Facades\DB;

/*
| The setup checklist (task 22a): every step is read from the real state of the
| instance, never from a tick that somebody stored. Skipping is the one thing
| the operator decides, and only for an optional step.
*/

it('derives each step only from real state, never from a stored tick', function () {
    $operator = User::factory()->operator()->create();

    expect(setupStates($operator))->toBe([
        'second_factor' => 'open',
        'mail' => 'open',
        'plex' => 'open',
        'satellite' => 'not_applicable',
        'media_share' => 'open',
        'syncthing' => 'open',
        'grants' => 'open',
        'first_invite' => 'open',
    ]);

    // A Plex whose last test succeeded: done. The same Plex after a test that failed: open again.
    $plex = testedConnection(ConnectionKind::Plex, 'ok');
    expect(setupStates($operator)['plex'])->toBe('done');

    $plex->update(['last_status' => probeAnswer('unreachable')]);
    expect(setupStates($operator)['plex'])->toBe('open');

    // A Plex that was never tested is not done either.
    $plex->update(['last_status' => null]);
    expect(setupStates($operator)['plex'])->toBe('open');

    // A stored tick for a step changes nothing: not for a required step, not for an optional one.
    DB::table('setup_state')->insert(['id' => 1, 'skipped_steps' => json_encode(['media_share', 'first_invite', 'plex']), 'completed_at' => now()]);
    $states = setupStates($operator);
    expect($states['media_share'])->toBe('open')
        ->and($states['first_invite'])->toBe('open')
        // Skipping is the operator's decision about an optional step that is still open; it is not "done".
        ->and($states['plex'])->toBe('skipped');
});

it('lets a step that is really done win over the decision to skip it', function () {
    $operator = User::factory()->operator()->create();
    app(SetupState::class)->skip(SetupStep::Plex, Actor::user($operator));
    expect(setupStates($operator)['plex'])->toBe('skipped');

    testedConnection(ConnectionKind::Plex, 'ok');

    expect(setupStates($operator)['plex'])->toBe('done');
});

it('says what the real state of each step is', function () {
    $operator = User::factory()->operator()->create();
    $states = fn () => setupStates($operator);

    testedConnection(ConnectionKind::Syncthing, 'unauthorized');
    expect($states()['syncthing'])->toBe('open');
    testedConnection(ConnectionKind::Syncthing, 'ok');
    expect($states()['syncthing'])->toBe('done');

    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    expect($states()['media_share'])->toBe('done')->and($states()['grants'])->toBe('open');

    // A rule that lost its folder (orphaned) is not a rule that shares anything.
    $grant = Grant::query()->create(['media_share_id' => $share->id, 'user_id' => null, 'relative_path' => 'Old']);
    $grant->forceFill(['orphaned_at' => now()])->save();
    expect($states()['grants'])->toBe('open');
    Grant::query()->create(['media_share_id' => $share->id, 'user_id' => null, 'relative_path' => '']);
    expect($states()['grants'])->toBe('done');

    expect($states()['first_invite'])->toBe('open');
    $issued = app(InvitationService::class)->issue(Actor::user($operator));
    expect($states()['first_invite'])->toBe('done');
    // An invitation taken back is no invitation sent.
    $issued->invitation->forceFill(['revoked_at' => now()])->save();
    expect($states()['first_invite'])->toBe('open');
});

it('wants a passkey or an authenticator app together with recovery codes that are not used up', function () {
    $operator = User::factory()->operator()->create();
    $states = fn () => setupStates($operator)['second_factor'];

    expect($states())->toBe('open');

    withConfirmedTotp($operator);
    expect($states())->toBe('open', 'a factor without recovery codes is a lockout waiting to happen');

    $codes = app(RecoveryCodes::class);
    $plain = $codes->regenerate($operator, 'totp', 'app');
    expect($states())->toBe('done');

    foreach ($plain as $code) {
        $codes->consume($operator, $code);
    }
    expect($codes->remaining($operator))->toBe(0)
        ->and($states())->toBe('open');

    // Codes without a factor do not count either.
    $other = User::factory()->operator()->create();
    $codes->regenerate($other, 'totp', 'app');
    expect(setupStates($other)['second_factor'])->toBe('open');

    // A passkey is a second factor as well.
    $withPasskey = User::factory()->operator()->create();
    registerPasskeyFor($withPasskey);
    $codes->regenerate($withPasskey, 'passkey', (string) $withPasskey->passkeys()->firstOrFail()->getKey());
    expect(setupStates($withPasskey)['second_factor'])->toBe('done');
});

it('judges the second factor of the account that asks, and of every operator for the console', function () {
    $ready = withSecondFactor(User::factory()->operator()->create());
    $bare = User::factory()->operator()->create();

    expect(setupStates($ready)['second_factor'])->toBe('done')
        ->and(setupStates($bare)['second_factor'])->toBe('open')
        // The console has no account: the step is done when every operator has one.
        ->and(setupStates()['second_factor'])->toBe('open');

    withSecondFactor($bare);
    expect(setupStates()['second_factor'])->toBe('done');
});

it('marks satellite not applicable without a satellite share', function () {
    $operator = User::factory()->operator()->create();
    $satellite = connectedSatellite();

    // A registered satellite alone changes nothing: the step belongs to a share that lives there.
    expect(setupStates($operator)['satellite'])->toBe('not_applicable');

    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    expect(setupStates($operator)['satellite'])->toBe('not_applicable');

    setupSatelliteShare($satellite);
    expect(setupStates($operator)['satellite'])->toBe('done');

    // Once applicable it is required, and it follows the satellite: silent for ten minutes is not connected.
    $satellite->forceFill(['last_seen_at' => now()->subMinutes(20)])->save();
    $status = collect(app(SetupChecklist::class)->forActor(Actor::user($operator)))->firstWhere('step', SetupStep::Satellite);
    expect($status->state->value)->toBe('open')->and($status->required)->toBeTrue();

    $satellite->forceFill(['last_seen_at' => now()->subSeconds(100), 'revoked_at' => now()])->save();
    expect(setupStates($operator)['satellite'])->toBe('open');
});

it('knows which steps are optional', function () {
    expect(array_map(fn (SetupStep $s) => $s->value, optionalSteps()))->toBe(['mail', 'plex'])
        ->and(SetupStep::values())->toBe(['second_factor', 'mail', 'plex', 'satellite', 'media_share', 'syncthing', 'grants', 'first_invite']);

    $required = collect(app(SetupChecklist::class)->forActor(Actor::cli('test')))->where('required', true)->map(fn ($s) => $s->step->value)->values()->all();
    expect($required)->toBe(['second_factor', 'satellite', 'media_share', 'syncthing', 'grants', 'first_invite']);
});

it('refuses to skip a required step', function () {
    $operator = User::factory()->operator()->create();
    $state = app(SetupState::class);

    foreach (SetupStep::cases() as $step) {
        if ($step->optional()) {
            continue;
        }
        expect(fn () => $state->skip($step, Actor::user($operator)))->toThrow(StepNotSkippable::class);
    }

    expect($state->skipped())->toBe([])
        ->and(AuditEntry::query()->where('action', AuditAction::SetupStepSkipped->value)->count())->toBe(0);
});

it('skips an optional step once and logs the step, nothing else', function () {
    $operator = User::factory()->operator()->create();
    $state = app(SetupState::class);

    $state->skip(SetupStep::Mail, Actor::user($operator));
    $state->skip(SetupStep::Mail, Actor::user($operator));

    expect($state->skipped())->toBe([SetupStep::Mail])
        ->and(setupStates($operator)['mail'])->toBe('skipped');

    $entry = AuditEntry::query()->where('action', AuditAction::SetupStepSkipped->value)->latest('id')->firstOrFail();
    expect($entry->context)->toBe(['step' => 'mail']);
});

it('takes the permissions of the page a step opens', function () {
    // An account that may change settings but not connections: the plex step is not its to do.
    $account = setupAccountWith();
    $this->actingAs($account);
    asSession($account);

    $steps = collect(app(SetupChecklist::class)->forActor(Actor::user($account)))->keyBy(fn ($s) => $s->step->value);

    expect($steps['mail']->allowed)->toBeTrue()
        ->and($steps['second_factor']->allowed)->toBeTrue('the own second factor needs no permission')
        ->and($steps['plex']->allowed)->toBeFalse()
        ->and($steps['syncthing']->allowed)->toBeFalse()
        ->and($steps['media_share']->allowed)->toBeFalse()
        ->and($steps['grants']->allowed)->toBeFalse()
        ->and($steps['first_invite']->allowed)->toBeFalse();

    // All permissions of a step are needed: the users page alone is not an invitation.
    $viewer = setupAccountWith(Permission::UsersView);
    asSession($viewer);
    expect(collect(app(SetupChecklist::class)->forActor(Actor::user($viewer)))->firstWhere('step', SetupStep::FirstInvite)->allowed)->toBeFalse();

    $inviter = setupAccountWith(Permission::UsersView, Permission::InvitationsCreate);
    asSession($inviter);
    expect(collect(app(SetupChecklist::class)->forActor(Actor::user($inviter)))->firstWhere('step', SetupStep::FirstInvite)->allowed)->toBeTrue();
});

it('links the media_share step to /media-shares/new with a return path to the wizard', function () {
    $step = collect(app(SetupChecklist::class)->forActor(Actor::cli('test')))->firstWhere('step', SetupStep::MediaShare);

    expect($step->href)->toBe('/media-shares/new?return=/first-run');
});

it('points each step at the page that does it', function () {
    $hrefs = fn () => collect(app(SetupChecklist::class)->forActor(Actor::cli('test')))->mapWithKeys(fn ($s) => [$s->step->value => $s->href])->all();

    expect($hrefs())->toBe([
        'second_factor' => '/account',
        'mail' => '/settings/mail',
        'plex' => '/admin/connections/new/plex',
        'satellite' => '/satellites',
        'media_share' => '/media-shares/new?return=/first-run',
        'syncthing' => '/admin/connections/new/syncthing',
        'grants' => '/media-shares',
        'first_invite' => '/users',
    ]);

    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main']);
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    expect($hrefs()['plex'])->toBe('/admin/connections/plex-main')
        ->and($hrefs()['grants'])->toBe('/media-shares/'.$share->id.'/grants');
    expect($plex->slug)->toBe('plex-main');
});
