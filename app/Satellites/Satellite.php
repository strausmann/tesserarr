<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use App\Authorization\Permission;
use App\Authorization\PermissionSubject;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

/**
 * A satellite (task 18, Spec 16.2): an installation next to a media share that
 * dials out to this instance, with a token of its own that carries exactly
 * `satellite.execute`. It is an owner of tokens like an account, and a
 * PermissionSubject like one: the Authorizer decides for it with the same
 * function (ADR-0016), and a revoked satellite is blocked at once.
 *
 * Both permission methods read the row from the database, never from the
 * loaded model: a revocation takes effect with the next request, not when the
 * model next loads (the same rule as for a locked account).
 *
 * @property int $id
 * @property string $name
 * @property string|null $version
 * @property int|null $protocol
 * @property list<string> $capabilities what the satellite said it can do in its last heartbeat
 * @property list<string> $roots the names of the roots it has locally
 * @property list<int> $active_job_ids
 * @property list<int> $finished_job_ids
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'version', 'protocol', 'capabilities', 'roots', 'active_job_ids', 'finished_job_ids', 'last_seen_at'])]
final class Satellite extends Model implements AuthenticatableContract, PermissionSubject
{
    use Authenticatable;
    use HasApiTokens;

    protected $table = 'satellites';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'roots' => 'array',
            'active_job_ids' => 'array',
            'finished_job_ids' => 'array',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return HasMany<SatelliteJob, $this> */
    public function jobs(): HasMany
    {
        return $this->hasMany(SatelliteJob::class);
    }

    /** @return list<Permission> */
    public function grantedPermissions(): array
    {
        return $this->isBlocked() ? [] : [Permission::SatelliteExecute];
    }

    /** Revoked, or no longer there. Read from the database on every call. */
    public function isBlocked(): bool
    {
        if (! $this->exists) {
            return true;
        }

        $row = DB::table('satellites')->where('id', $this->getKey())->first(['revoked_at']);

        return $row === null || $row->revoked_at !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
