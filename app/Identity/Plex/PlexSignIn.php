<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use App\Concurrency\ConcurrencyBarrier;
use App\Identity\DisabledSignIns;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Turns the identity of an approved Plex PIN into an account (task 14).
 * Plex only delivers an identity; admission stays with the invitation
 * (ADR-0067):
 *
 * 1. Redeeming an invitation (the PIN carries it): InvitationService::redeem.
 *    A locked account is refused inside the transaction, so the redemption
 *    is not recorded (the lesson of OIDC task review M1).
 * 2. The identity (`plex`, the numeric account id) exists: its account,
 *    unless it is locked.
 * 3. Otherwise no account. There is no auto-link: the address Plex reports
 *    is not a verified address of ours (Spec 16.17 a names OIDC).
 *
 * Plex identities are never bound by auto-link, so none waits for the own
 * second factor (`requires_own_factor`); the trust setting of the method
 * decides at the door (MfaPolicy).
 */
final class PlexSignIn
{
    public function __construct(
        private readonly IdentityLinker $linker,
        private readonly InvitationService $invitations,
        private readonly ConnectionInterface $db,
        private readonly LoginMethodGuard $guard,
        private readonly ConcurrencyBarrier $barrier,
        private readonly DisabledSignIns $disabled,
    ) {}

    /** @throws PlexSignInFailed */
    public function complete(IdentityClaim $claim, string $intent, #[SensitiveParameter] ?string $invitation, string $ip, bool $factorAcknowledged = false): User
    {
        if ($intent === PlexPinFlow::REDEEM) {
            try {
                return $this->db->transaction(function () use ($invitation, $claim, $ip, $factorAcknowledged): User {
                    $redeemed = $this->invitations->redeem((string) $invitation, $claim, $ip, $factorAcknowledged);
                    // The shared lock of the guard, then the switch (LoginMethodGuard::enterMethod, #222). Only now that
                    // the account rows are locked, and a refusal rolls the redemption back.
                    if (! $this->guard->enterMethod(LoginMethod::Plex)) {
                        throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE);
                    }
                    $this->barrier->reached('method.entered');

                    return $this->unlocked($redeemed->user);
                });
            } catch (InvitationNotRedeemable $e) {
                throw new PlexSignInFailed(PlexSignInFailed::INVITATION, $e);
            }
        }

        $identity = $this->linker->find($claim);
        if ($identity === null) {
            throw new PlexSignInFailed(PlexSignInFailed::NO_ACCOUNT);
        }
        if ($this->disabled->identity($identity)) {
            throw new PlexSignInFailed(PlexSignInFailed::DISABLED);
        }

        return $this->unlocked($identity->user);
    }

    private function unlocked(User $user): User
    {
        if ($user->locked_at !== null) {
            throw new PlexSignInFailed(PlexSignInFailed::LOCKED);
        }

        return $user;
    }
}
