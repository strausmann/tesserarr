<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Catalog\Grant;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Http\Ui\Audience;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Mail\MailAccount;
use App\MediaShares\MediaShare;
use App\MediaShares\SiteType;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use App\Satellites\Satellite;
use App\Satellites\SatelliteStatus;

/**
 * What the first run still lacks (task 22a). One line per step, in the order
 * of the wizard.
 *
 * "Done" is read from the state of the instance (a Plex whose last test
 * succeeded, a share that exists, an invitation that was issued) and from
 * nothing else: no tick is stored, and a step stays open until what it asks
 * for is really there. What the operator decides is only to skip an optional
 * step that is still open (SetupState). Nothing here writes.
 *
 * The permissions of each step are those of the page it opens (SetupStep).
 * They are asked through the gate, that is through the Authorizer, for the
 * account that asks; the console counts as the operator and may do all.
 */
final class SetupChecklist
{
    public function __construct(
        private readonly SetupState $state,
        private readonly MfaPolicy $mfa,
        private readonly RecoveryCodes $codes,
    ) {}

    /** @return list<StepStatus> */
    public function forActor(Actor $actor): array
    {
        $skipped = $this->state->skipped();
        $granted = $this->granted($actor);
        $satelliteShares = MediaShare::query()->where('site_type', SiteType::Satellite->value)->exists();

        $statuses = [];
        foreach (SetupStep::cases() as $step) {
            $state = match (true) {
                $step === SetupStep::Satellite && ! $satelliteShares => StepState::NotApplicable,
                $this->isDone($step, $actor) => StepState::Done,
                $step->optional() && in_array($step, $skipped, true) => StepState::Skipped,
                default => StepState::Open,
            };

            $statuses[] = new StepStatus(
                $step,
                $state,
                ! $step->optional(),
                $this->href($step),
                $granted === null || array_diff(Permission::values($this->permissionsFor($step)), Permission::values($granted)) === [],
            );
        }

        return $statuses;
    }

    /**
     * The permissions the account holds in this request; null for the console,
     * which may do everything.
     *
     * @return list<Permission>|null
     */
    private function granted(Actor $actor): ?array
    {
        return $actor->user === null ? null : Audience::granted($actor->user);
    }

    private function isDone(SetupStep $step, Actor $actor): bool
    {
        return match ($step) {
            SetupStep::SecondFactor => $this->secondFactorDone($actor),
            SetupStep::Mail => MailAccount::current()->isReady(),
            SetupStep::Plex => $this->connectionAnswers(ConnectionKind::Plex),
            SetupStep::Syncthing => $this->connectionAnswers(ConnectionKind::Syncthing),
            SetupStep::Satellite => $this->satellitesConnected(),
            SetupStep::MediaShare => MediaShare::query()->exists(),
            SetupStep::Grants => Grant::query()->whereNull('orphaned_at')->exists(),
            SetupStep::FirstInvite => Invitation::query()->where('kind', InvitationKind::Access->value)->whereNull('revoked_at')->exists(),
        };
    }

    /**
     * A passkey or an authenticator app, and recovery codes of which some are
     * left. The account that asks is judged; the console has none and asks
     * the operators (everybody who may change the settings) all at once.
     */
    private function secondFactorDone(Actor $actor): bool
    {
        if ($actor->user !== null) {
            return $this->hasReadyFactor($actor->user);
        }

        $operators = User::query()->get()->filter(fn (User $user) => in_array(Permission::SettingsManage, $user->grantedPermissions(), true));

        return $operators->isNotEmpty() && $operators->every(fn (User $user) => $this->hasReadyFactor($user));
    }

    private function hasReadyFactor(User $user): bool
    {
        return $this->mfa->hasSecondFactor($user) && $this->codes->remaining($user) > 0;
    }

    /** Whether a connection of $kind exists whose last test succeeded. */
    private function connectionAnswers(ConnectionKind $kind): bool
    {
        return Connection::query()->where('kind', $kind->value)->get()->contains(fn (Connection $c) => $c->lastState() === 'ok');
    }

    /** Whether every satellite that carries a share is connected: heard from lately and not revoked. */
    private function satellitesConnected(): bool
    {
        $ids = MediaShare::query()->where('site_type', SiteType::Satellite->value)->whereNotNull('satellite_id')->pluck('satellite_id')->unique();
        if ($ids->isEmpty()) {
            return false;
        }

        $satellites = Satellite::query()->whereIn('id', $ids)->get();
        $now = now();

        return $satellites->count() === $ids->count() && $satellites->every(
            fn (Satellite $s) => in_array(SatelliteStatus::for($s, $now), [SatelliteStatus::ONLINE, SatelliteStatus::STALE], true),
        );
    }

    /**
     * What the page behind the step's link needs: the step's own permissions,
     * and for the rules step without any share the list of shares it sends to.
     *
     * @return list<Permission>
     */
    public function permissionsFor(SetupStep $step): array
    {
        $needs = $step->permissions();
        if ($step === SetupStep::Grants && ! MediaShare::query()->exists()) {
            $needs[] = Permission::SharesManage;
        }

        return $needs;
    }

    /** The page that does the step: the connection to look at when there is one, the form for a new one when not. */
    private function href(SetupStep $step): string
    {
        return match ($step) {
            SetupStep::SecondFactor => '/account',
            SetupStep::Mail => '/settings/mail',
            SetupStep::Plex => $this->connectionPage(ConnectionKind::Plex),
            SetupStep::Syncthing => $this->connectionPage(ConnectionKind::Syncthing),
            SetupStep::Satellite => '/satellites',
            SetupStep::MediaShare => '/media-shares/new?return=/first-run',
            SetupStep::Grants => $this->grantsPage(),
            SetupStep::FirstInvite => '/users',
        };
    }

    /**
     * The connection of $kind a step shows: one that does not answer yet, so the person sees what is missing,
     * otherwise the first by name.
     */
    public function connectionOf(ConnectionKind $kind): ?Connection
    {
        $connections = Connection::query()->where('kind', $kind->value)->orderBy('name')->get();

        return $connections->first(fn (Connection $c) => $c->lastState() !== 'ok') ?? $connections->first();
    }

    private function connectionPage(ConnectionKind $kind): string
    {
        $slug = $this->connectionOf($kind)?->slug;

        return $slug === null ? '/admin/connections/new/'.$kind->value : '/admin/connections/'.$slug;
    }

    private function grantsPage(): string
    {
        $id = MediaShare::query()->orderBy('id')->value('id');

        return $id === null ? '/media-shares' : '/media-shares/'.$id.'/grants';
    }
}
