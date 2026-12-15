<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the tests of the setup checklist (task 22a): an operator whose
| whole first run is done, and the state of every step by name. Loaded by
| tests/Pest.php.
*/

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Catalog\Grant;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Invitations\InvitationService;
use App\MediaShares\MediaShare;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use App\Satellites\Satellite;
use App\Setup\SetupChecklist;
use App\Setup\SetupStep;

/** The last answer of a probe, as ConnectionTester stores it. */
function probeAnswer(string $state): array
{
    return ['state' => $state, 'version' => $state === 'ok' ? '1.0.0' : null, 'latency_ms' => 10, 'error_class' => $state === 'ok' ? null : 'timeout', 'reauth_required' => false];
}

/** A connection of $kind whose last test ended in $state. */
function testedConnection(ConnectionKind $kind, string $state = 'ok'): Connection
{
    return connectionOf($kind, ['last_status' => probeAnswer($state), 'last_checked_at' => now()]);
}

/** An authenticator app and a set of recovery codes: the second factor of the first run. */
function withSecondFactor(User $user): User
{
    withConfirmedTotp($user);
    app(RecoveryCodes::class)->regenerate($user, 'totp', 'app');

    return $user;
}

/** The state of every step of the checklist for $actor, by step name. */
function setupStates(?User $user = null): array
{
    $actor = $user === null ? Actor::cli('test') : Actor::user($user);

    $states = [];
    foreach (app(SetupChecklist::class)->forActor($actor) as $status) {
        $states[$status->step->value] = $status->state->value;
    }

    return $states;
}

/** Does everything the first run asks for, as an operator. */
function completeFirstRun(User $operator): void
{
    withSecondFactor($operator);
    testedConnection(ConnectionKind::Syncthing);
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    Grant::query()->create(['media_share_id' => $share->id, 'user_id' => null, 'relative_path' => '']);
    app(InvitationService::class)->issue(Actor::user($operator));
}

/** A satellite that was heard from a moment ago. */
function connectedSatellite(string $name = 'NAS'): Satellite
{
    return Satellite::query()->create(['name' => $name, 'last_seen_at' => now()->subSeconds(5)]);
}

/** A share that lives at $satellite. */
function setupSatelliteShare(Satellite $satellite, string $name = 'Archive'): MediaShare
{
    return MediaShare::query()->create(['name' => $name, 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);
}

/** An account whose role holds exactly $permissions and whom the setup concerns (settings.manage). */
function setupAccountWith(Permission ...$permissions): User
{
    return accountWithCustomRole(Permission::SettingsManage, ...$permissions);
}

/** @return list<SetupStep> */
function optionalSteps(): array
{
    return array_values(array_filter(SetupStep::cases(), fn (SetupStep $step) => $step->optional()));
}
