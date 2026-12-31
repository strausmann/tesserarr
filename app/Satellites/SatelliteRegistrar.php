<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Broadcasting\SatelliteStatusAnnouncer;
use App\Mfa\LiveSession;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Registers and revokes satellites (task 18, Spec 16.2): its own way to issue
 * a token, because a satellite token belongs to the satellite and not to an
 * account. `TokenIssuer` stays responsible for user tokens only and refuses
 * `satellite.execute` on them.
 *
 * - Needs `satellites.manage` of the actor, read from the database now (the
 *   route's gate decided already; this is the second check, for the console
 *   and for any other caller). The operator's console (Actor::cli) counts as
 *   the operator. A token, a satellite, a guest or the first-run actor never
 *   registers or revokes one.
 * - The token is a Sanctum token on the Satellite model with exactly
 *   `satellite.execute`, no expiry: a satellite is revoked, not renewed.
 * - Registration, revocation and refusals are in the audit log, in the same
 *   transaction as the change, naming the satellite by id and name, never the
 *   token.
 */
final class SatelliteRegistrar
{
    public const NAME_MAX = 80;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $db,
        private readonly SatelliteJobs $jobs,
        private readonly SatelliteStatusAnnouncer $announcer,
    ) {}

    /**
     * @throws SatelliteRequestRefused
     */
    public function register(Actor $by, string $name): IssuedSatelliteToken
    {
        $this->assertMayManage($by, AuditAction::SatelliteRegistered);
        $name = self::name($name);

        try {
            return $this->db->transaction(function () use ($by, $name): IssuedSatelliteToken {
                // A credential is not issued with a session that ended meanwhile (ADR-0030).
                LiveSession::lockAccount($by->user);
                $satellite = Satellite::query()->create(['name' => $name]);
                $token = $satellite->createToken('satellite', [Permission::SatelliteExecute->value]);
                $this->audit->record(AuditAction::SatelliteRegistered, $by, $satellite, ['satellite' => $name]);
                // Another operator's open page shows the new row (task 22).
                $this->announcer->announce($satellite);

                return new IssuedSatelliteToken($satellite, $token->plainTextToken);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new SatelliteRequestRefused(SatelliteRequestRefused::NAME_TAKEN);
        }
    }

    /**
     * Ends the satellite's token at once and gives its open jobs up. The row
     * and its media shares stay. Revoking a revoked satellite changes nothing.
     *
     * @throws SatelliteRequestRefused
     */
    public function revoke(Actor $by, Satellite $satellite): void
    {
        $this->assertMayManage($by, AuditAction::SatelliteRevoked, $satellite);

        $this->db->transaction(function () use ($by, $satellite): void {
            // The actor before the satellite (a person or a token; the console has none).
            LiveSession::lockActor();
            /** @var Satellite|null $locked */
            $locked = Satellite::query()->whereKey($satellite->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->revoked_at !== null) {
                return;
            }

            $locked->forceFill(['revoked_at' => now()])->save();
            $locked->tokens()->delete();
            $expired = $this->jobs->expireOpenJobs($locked);
            $this->audit->record(AuditAction::SatelliteRevoked, $by, $locked, ['satellite' => $locked->name, 'jobs_expired' => $expired]);
            $this->announcer->announce($locked);
        }, 3);
    }

    /** @throws SatelliteRequestRefused */
    private function assertMayManage(Actor $by, AuditAction $action, ?Satellite $subject = null): void
    {
        $allowed = match ($by->type) {
            Actor::CLI => true,
            Actor::USER => $by->user !== null
                && ! $by->user->isBlocked()
                && in_array(Permission::SatellitesManage, $by->user->grantedPermissions(), true),
            Actor::TOKEN, Actor::SATELLITE, Actor::GUEST, Actor::SETUP => false,
        };

        if (! $allowed) {
            $this->audit->record($action, $by, $subject, $subject === null ? [] : ['satellite' => $subject->name], AuditOutcome::Denied);

            throw new SatelliteRequestRefused(SatelliteRequestRefused::PERMISSION);
        }
    }

    /** Valid UTF-8, trimmed; 1 to NAME_MAX characters, no control or format characters. */
    private static function name(string $name): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            throw new SatelliteRequestRefused(SatelliteRequestRefused::NAME);
        }
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::NAME_MAX || preg_match('/\p{C}/u', $name) === 1) {
            throw new SatelliteRequestRefused(SatelliteRequestRefused::NAME);
        }

        return $name;
    }
}
