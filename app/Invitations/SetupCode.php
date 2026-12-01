<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\RoleGuard;
use App\Models\User;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The one-time code of the first run (Spec 9.1, operator decision of
 * 26.11.2026): while no active operator exists, whoever holds the code
 * becomes the first operator by redeeming it like an invitation (reserve,
 * then complete with a password or a passkey).
 *
 * The code is an invitation of kind `setup`: 32 random bytes, base64url,
 * only its SHA-256 stored, valid for VALID_HOURS. A new code revokes the
 * older ones, so exactly one is valid. Once an operator exists the open
 * codes are revoked and no new one is made.
 */
final class SetupCode
{
    public const VALID_HOURS = 24;

    /**
     * Set once, when the setup made the first operator: from then on the
     * first run is closed for good (Spec 9.1), also when the number of
     * active operators falls to 0 later (a lock by SQL, a restore, a future
     * delete path; task review M2). The way back is an invitation by
     * `artisan`, as the spec says.
     */
    public const COMPLETED = 'setup.completed_at';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
        private readonly Settings $settings,
    ) {}

    /** Is the first run still open: never completed, and no active operator? */
    public function isOpen(): bool
    {
        if ($this->completed()) {
            return false;
        }
        if ($this->guard->activeOperators() > 0) {
            // An operator made another way (artisan, or before task 11):
            // the first run is over for good from now on (re-review N1).
            self::record($this->db, null);

            return false;
        }

        return true;
    }

    public function completed(): bool
    {
        return $this->settings->get(self::COMPLETED) !== null;
    }

    /**
     * Records that $operator was made by the setup. Written directly, in the
     * transaction of the redemption: its audit entry (invitation.redeemed by
     * the actor `setup`) is the record of it, not a separate setting change.
     */
    public function complete(User $operator): void
    {
        self::record($this->db, (int) $operator->getKey());
    }

    /**
     * Stores the end of the first run, once: an existing mark is kept. Also
     * called by RoleGuard when a change makes the first active operator, by
     * whatever path (re-review N1).
     */
    public static function record(ConnectionInterface $db, ?int $by): void
    {
        $db->table('app_settings')->insertOrIgnore([
            'key' => self::COMPLETED,
            'value' => json_encode(CarbonImmutable::now()->toIso8601String(), JSON_THROW_ON_ERROR),
            'updated_by' => $by,
            'updated_at' => now(),
        ]);
    }

    /**
     * A new code, the older ones revoked; null once an operator exists
     * (then the open codes are revoked as well).
     */
    public function issue(Actor $by): ?string
    {
        return $this->db->transaction(function () use ($by): ?string {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [RoleGuard::OPERATORS_LOCK]);
            $this->revokeOpen();

            return $this->isOpen() ? $this->make($by) : null;
        }, 3);
    }

    /**
     * For the start of a web process (task review M3): a new code only when
     * none is valid, so a restart or a second instance does not revoke the
     * code someone is redeeming. Null when a valid one exists (see
     * openUntil()) or the first run is closed (then open codes are revoked).
     */
    public function issueUnlessOneIsValid(Actor $by): ?string
    {
        return $this->db->transaction(function () use ($by): ?string {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [RoleGuard::OPERATORS_LOCK]);
            if (! $this->isOpen()) {
                $this->revokeOpen();

                return null;
            }

            return $this->openUntil() === null ? $this->make($by) : null;
        }, 3);
    }

    /** Until when the valid setup code is valid; null when there is none. */
    public function openUntil(): ?CarbonImmutable
    {
        $until = $this->db->table('invitations')->where('kind', InvitationKind::Setup->value)
            ->whereNull('redeemed_at')->whereNull('revoked_at')
            ->whereRaw('expires_at > now()')
            ->max('expires_at');

        return $until === null ? null : CarbonImmutable::parse((string) $until);
    }

    private function make(Actor $by): string
    {
        $plain = InvitationService::newToken();
        $invitation = new Invitation;
        $invitation->forceFill([
            'token_hash' => Invitation::hashOf($plain),
            'kind' => InvitationKind::Setup,
            'created_by_actor' => ['type' => $by->type, 'id' => $by->id, 'label' => $by->label],
            'expires_at' => CarbonImmutable::now()->addHours(self::VALID_HOURS),
        ])->save();
        $this->audit->record(AuditAction::InvitationIssued, $by, $invitation, [
            'kind' => InvitationKind::Setup->value,
            'invitation' => (int) $invitation->getKey(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ]);

        return $plain;
    }

    /** Revokes every open setup code; the number revoked. */
    public function revokeOpen(): int
    {
        return $this->db->table('invitations')->where('kind', InvitationKind::Setup->value)
            ->whereNull('redeemed_at')->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }
}
