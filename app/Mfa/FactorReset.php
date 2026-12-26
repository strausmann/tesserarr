<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\PrivilegeEscalation;
use App\Broadcasting\LiveConnections;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\IssuedInvitation;
use App\Models\User;
use App\Privacy\EmailConfirmation;
use Illuminate\Database\ConnectionInterface;

/**
 * The last resort of Spec 9.3 (task 12, pre-flight K23): an operator removes
 * a second factor of another account (its authenticator app, one passkey or
 * all of them) and, in the same transaction, issues a recovery invitation
 * for it. Never one without the other, so an account is not left without a
 * way back in; never the own account (that is the own account page, with a
 * fresh second factor).
 *
 * The recovery invitation decides who may do it (InvitationService::issue:
 * `invitations.create`, `users.manage` and every permission the account
 * holds). The account's sessions (any driver, sign-in epoch) and "remember me" sign-ins end: whoever
 * held the lost device may hold a session too. Its recovery codes go with
 * its last second factor. Every reset is logged (`user.factor_reset`), a
 * refused one as denied.
 *
 * Exempt from the lockout rule of ADR-0025 (LoginMethodGuard::assertNoneLockedOut) on purpose, and the reason is the
 * recovery invitation: a reset of `passkey` or `all` does delete passkeys, which are a way to sign in, but it issues the
 * account a recovery invitation in the same transaction, so the account has a way back for as long as that invitation
 * is valid (it runs out, and an operator can revoke it). Refusing the reset would take away the operator's last resort
 * for someone who lost the device. What the reset leaves, and how to deal with it after a takeover: the operator guide.
 *
 * It also ends what the owner (or somebody who took the account over) had begun and not finished: a secret waiting for
 * its first code, an open link of an identity, and an address change waiting for its link (a link in the mail would
 * confirm the address of whoever asked, after the reset: I4).
 */
final class FactorReset
{
    public const FACTORS = ['totp', 'passkey', 'all'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly InvitationService $invitations,
        private readonly RecoveryCodes $codes,
        private readonly MfaPolicy $policy,
        private readonly AuditLogger $audit,
        private readonly EmailConfirmation $email,
        private readonly LiveConnections $live,
    ) {}

    /**
     * @throws FactorResetRefused when the factor is unknown, not there, or the account is the actor's own
     * @throws PrivilegeEscalation when $actor may not issue a recovery invitation for $user
     */
    public function reset(User $actor, User $user, string $factor, ?int $passkeyId = null): IssuedInvitation
    {
        $context = array_filter(['factor' => mb_substr($factor, 0, 16), 'passkey' => $passkeyId], fn ($v) => $v !== null);

        try {
            if ($actor->is($user)) {
                throw new FactorResetRefused(FactorResetRefused::OWN_ACCOUNT);
            }
            if (! in_array($factor, self::FACTORS, true) || ($factor === 'passkey') !== ($passkeyId !== null)) {
                throw new FactorResetRefused(FactorResetRefused::UNKNOWN_FACTOR);
            }

            $issued = $this->db->transaction(function () use ($actor, $user, $factor, $passkeyId, &$context): IssuedInvitation {
                // Locks the accounts and checks the permissions first.
                $issued = $this->invitations->issue(Actor::user($actor), InvitationKind::Recovery, $user);
                $context['invitation'] = (int) $issued->invitation->getKey();

                // The route loaded $user before the lock above (#210): what the owner's set-up committed since is not on
                // that model. TotpSecrets therefore reads and writes the locked row, never the model.
                $removed = match ($factor) {
                    'totp' => $this->removeTotp($user),
                    'passkey' => $user->passkeys()->whereKey($passkeyId)->delete() === 1,
                    default => $this->removeAll($user),
                };
                if (! $removed) {
                    throw new FactorResetRefused(FactorResetRefused::NOT_THERE);
                }
                // A set-up the owner abandoned must not be confirmable after the reset.
                TotpSecrets::dropPending($user);
                // A link the owner began in a session that is ending now is not finished by anyone else.
                $this->email->release($user, Actor::user($actor));
                $this->db->table('link_intents')->where('user_id', $user->getKey())->whereNull('used_at')->update(['used_at' => now()]);
                if (! $this->policy->hasSecondFactor($user->refresh())) {
                    $this->codes->forget($user);
                }
                $this->signOut($user);
                $this->audit->record(AuditAction::FactorReset, Actor::user($actor), $user, $context);

                return $issued;
            }, 3);

            // The sessions are over: what they have open ends with them (ADR-0025).
            $this->live->close((int) $user->getKey());

            return $issued;
        } catch (PrivilegeEscalation $refused) {
            $this->audit->record(AuditAction::FactorReset, Actor::user($actor), $user, $context, AuditOutcome::Denied);

            throw $refused;
        } catch (FactorResetRefused $refused) {
            // Every refused reset is logged with its reason (review round 1, M7).
            $this->audit->record(AuditAction::FactorReset, Actor::user($actor), $user, [...$context, 'reason' => $refused->reason], AuditOutcome::Denied);

            throw $refused;
        }
    }

    private function removeTotp(User $user): bool
    {
        return TotpSecrets::revoke($user);
    }

    private function removeAll(User $user): bool
    {
        $totp = $this->removeTotp($user);
        $passkeys = $user->passkeys()->delete();

        return $totp || $passkeys > 0;
    }

    /**
     * Ends every session of the account, whatever the session driver: the
     * sign-in epoch goes up (SignOutLockedAccount compares it with the one
     * the session got at sign-in), and "remember me" cannot sign it in again
     * (review round 1, M5).
     */
    private function signOut(User $user): void
    {
        $user->forceFill(['remember_token' => null, 'sign_in_epoch' => $user->sign_in_epoch + 1])->save();
    }
}
