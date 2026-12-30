<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\Roles;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\Satellite;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Compares a restored database with the one it replaces and takes over what was
 * taken away since the backup (ADR-0034): revoked API tokens and satellites,
 * locked and removed accounts. Rights taken from an account are only reported,
 * the operator may be restoring exactly to undo that.
 *
 * The current database is only read. It is compared only when it continues from
 * the backup: it holds the newest audit entry of the backup, with the same id
 * and time. A database of another installation, a fresh one, or one that went
 * back behind the backup before, says nothing about what was taken away.
 *
 * A token counts as still there only when the current database holds the same
 * id **and** the same hash: ids are reused after a restore.
 */
final class CarryOver
{
    /**
     * Writes to $new inside the caller's transaction; the audit entries go to
     * the connection named $connection (the same database).
     */
    public function apply(?Connection $old, Connection $new, string $connection): CarryOverResult
    {
        $result = new CarryOverResult;
        try {
            $result->notCompared = $this->whyNotComparable($old, $new);
            if ($result->notCompared === null) {
                /** @var Connection $old */
                $state = $this->read($old);
            }
        } catch (Throwable) {
            $result->notCompared = 'the current database could not be read';
        }
        if ($result->notCompared !== null || ! isset($state)) {
            return $result;
        }

        DB::usingConnection($connection, function () use ($new, $state, $result): void {
            $this->revokeTokens($new, $state['tokens'], $result);
            $this->lockAccounts($new, $state['accounts'], $result);
        });
        $this->reportRights($new, $state, $result);

        return $result;
    }

    private function whyNotComparable(?Connection $old, Connection $new): ?string
    {
        if ($old === null) {
            return 'the current database could not be read';
        }
        foreach (['users', 'audit_entries', 'personal_access_tokens'] as $table) {
            if (! $new->getSchemaBuilder()->hasTable($table)) {
                return 'the backup is from a schema that cannot be compared';
            }
            if (! $old->getSchemaBuilder()->hasTable($table)) {
                return 'the current database is empty or of another schema';
            }
        }
        if ($old->table('users')->doesntExist()) {
            return 'the current database is empty';
        }
        $marker = $new->table('audit_entries')->orderByDesc('id')->first(['id', 'occurred_at', 'action']);
        if ($marker === null) {
            return 'the backup holds no log entry to recognise the current database by';
        }
        $continues = $old->table('audit_entries')->where('id', $marker->id)
            ->where('occurred_at', $marker->occurred_at)->where('action', $marker->action)->exists();

        return $continues ? null : 'the current database does not continue from this backup';
    }

    /**
     * @return array{tokens: array<int, string>, accounts: array<int, array{created_at: string, locked: bool}>, rights: array<int, array{permissions: list<string>, roles: list<string>}>}
     */
    private function read(Connection $old): array
    {
        /** @var array<int, string> $tokens */
        $tokens = $old->table('personal_access_tokens')->pluck('token', 'id')->all();
        $accounts = [];
        foreach ($old->table('users')->get(['id', 'created_at', 'locked_at']) as $row) {
            $accounts[(int) $row->id] = ['created_at' => (string) $row->created_at, 'locked' => $row->locked_at !== null];
        }

        return ['tokens' => $tokens, 'accounts' => $accounts, 'rights' => $this->rightsOf($old)];
    }

    /**
     * @param  array<int, string>  $current  id => hash of the tokens of the current database
     */
    private function revokeTokens(Connection $new, array $current, CarryOverResult $result): void
    {
        $audit = app(AuditLogger::class);
        $satelliteType = (new Satellite)->getMorphClass();
        $gone = $new->table('personal_access_tokens')->orderBy('id')
            ->get(['id', 'token', 'name', 'tokenable_type', 'tokenable_id', 'expires_at'])
            ->filter(fn (object $row): bool => ($current[(int) $row->id] ?? null) !== (string) $row->token);

        $satellites = [];
        foreach ($gone as $row) {
            if ($row->tokenable_type === $satelliteType) {
                $satellites[(int) $row->tokenable_id] = true;

                continue;
            }
            $new->table('personal_access_tokens')->where('id', $row->id)->delete();
            // An expired token was dead anyway; it is not news.
            if ($row->expires_at !== null && now()->greaterThan((string) $row->expires_at)) {
                continue;
            }
            $result->accesses[] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'owner' => (int) $row->tokenable_id];
            $subject = (new PersonalAccessToken)->forceFill(['id' => (int) $row->id]);
            $audit->record(AuditAction::TokenRevoked, Actor::console(), $subject, [
                'label' => (string) $row->name, 'owner' => (int) $row->tokenable_id, 'after' => 'restore',
            ]);
        }

        foreach (array_keys($satellites) as $id) {
            $this->revokeSatellite($new, $id, $result);
        }
    }

    private function revokeSatellite(Connection $new, int $id, CarryOverResult $result): void
    {
        $row = $new->table('satellites')->where('id', $id)->whereNull('revoked_at')->first(['name']);
        $new->table('personal_access_tokens')->where('tokenable_type', (new Satellite)->getMorphClass())->where('tokenable_id', $id)->delete();
        if ($row === null) {
            return;
        }
        $new->table('satellites')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
        $expired = $new->table('satellite_jobs')->where('satellite_id', $id)
            ->whereIn('status', [JobStatus::Queued->value, JobStatus::Claimed->value])
            ->update(['status' => JobStatus::Expired->value, 'result' => json_encode(['error' => 'revoked']), 'finished_at' => now(), 'updated_at' => now()]);

        $result->satellites[] = ['id' => $id, 'name' => (string) $row->name];
        app(AuditLogger::class)->record(AuditAction::SatelliteRevoked, Actor::console(), (new Satellite)->forceFill(['id' => $id]), [
            'satellite' => (string) $row->name, 'jobs_expired' => $expired, 'after' => 'restore',
        ]);
    }

    /**
     * @param  array<int, array{created_at: string, locked: bool}>  $current
     */
    private function lockAccounts(Connection $new, array $current, CarryOverResult $result): void
    {
        $locked = [];
        $returned = [];
        foreach ($new->table('users')->orderBy('id')->get(['id', 'username', 'created_at', 'locked_at']) as $row) {
            $account = ['id' => (int) $row->id, 'username' => (string) $row->username];
            // The same id with another creation time is another account: the one of the backup is gone.
            $now = $current[$account['id']] ?? null;
            if ($now === null || $now['created_at'] !== (string) $row->created_at) {
                if ($row->locked_at === null) {
                    $returned[$account['id']] = $account;
                }
            } elseif ($now['locked'] && $row->locked_at === null) {
                $locked[$account['id']] = $account;
            }
        }

        // Never lock the last operators: nobody could unlock them in the interface.
        $operators = $this->activeOperators($new);
        if ($operators !== [] && array_diff($operators, array_keys($locked + $returned)) === []) {
            foreach ($operators as $id) {
                $result->leftOpen[] = $locked[$id] ?? $returned[$id];
                unset($locked[$id], $returned[$id]);
            }
        }

        foreach ([...$locked, ...$returned] as $account) {
            $new->table('users')->where('id', $account['id'])->update(['locked_at' => now()]);
            app(AuditLogger::class)->record(AuditAction::UserLocked, Actor::console(), (new User)->forceFill(['id' => $account['id']]), ['after' => 'restore']);
        }
        $result->locked = array_values($locked);
        $result->returned = array_values($returned);
    }

    /** @return list<int> the accounts with the role operator that are not locked */
    private function activeOperators(Connection $new): array
    {
        if (! $new->getSchemaBuilder()->hasTable('model_has_roles')) {
            return [];
        }

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $new->table('users')
            ->join('model_has_roles', function ($join): void {
                $join->on('model_has_roles.model_id', '=', 'users.id')
                    ->where('model_has_roles.model_type', '=', (new User)->getMorphClass());
            })
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', Roles::OPERATOR)
            ->where('roles.guard_name', Roles::GUARD)
            ->whereNull('users.locked_at')
            ->pluck('users.id')->all()));
    }

    /**
     * @return array<int, array{permissions: list<string>, roles: list<string>}>
     */
    private function rightsOf(Connection $db): array
    {
        if (! $db->getSchemaBuilder()->hasTable('model_has_roles')) {
            return [];
        }
        $rows = $db->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->leftJoin('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->orderBy('permissions.name')
            ->get(['model_has_roles.model_id as id', 'roles.name as role', 'permissions.name as permission']);

        $rights = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $rights[$id] ??= ['permissions' => [], 'roles' => []];
            if ($row->permission !== null) {
                $rights[$id]['permissions'][] = (string) $row->permission;
            }
            if (! in_array((string) $row->role, $rights[$id]['roles'], true)) {
                $rights[$id]['roles'][] = (string) $row->role;
            }
        }

        return $rights;
    }

    /**
     * @param  array{tokens: array<int, string>, accounts: array<int, array{created_at: string, locked: bool}>, rights: array<int, array{permissions: list<string>, roles: list<string>}>}  $current
     */
    private function reportRights(Connection $new, array $current, CarryOverResult $result): void
    {
        $returned = array_column($result->returned, 'id');
        foreach ($this->rightsOf($new) as $id => $rights) {
            if (! isset($current['accounts'][$id]) || in_array($id, $returned, true)) {
                continue;
            }
            $before = $current['rights'][$id] ?? ['permissions' => [], 'roles' => []];
            if (array_diff($rights['permissions'], $before['permissions']) === []) {
                continue;
            }
            $result->rights[] = [
                'id' => $id,
                'username' => (string) $new->table('users')->where('id', $id)->value('username'),
                'roles' => implode(', ', $rights['roles']),
                'before' => $before['roles'] === [] ? 'none' : implode(', ', $before['roles']),
            ];
        }
    }
}
