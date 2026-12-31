<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\Roles;
use App\Database\InstanceIdentity;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Privacy\EmailConfirmation;
use App\Satellites\JobStatus;
use App\Satellites\Satellite;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Compares a restored database with what the database in use says
 * (CurrentState) and takes over what was taken away since the backup
 * (ADR-0034). It fails closed: a token, satellite or account that the backup
 * holds and the current database does not is treated as revoked or removed.
 * Ways in that come back with an account (passkeys, factors, identities,
 * passwords, recovery codes) and rules and rights are reported, not changed:
 * the operator may be restoring exactly to undo that.
 *
 * Only a database of another installation (another instance number) says
 * nothing about this one, and so does a backup without a number that shares
 * nothing with it. Everything else is compared.
 *
 * A token counts as still there only when the current database holds the same
 * id **and** the same hash, an account or satellite when it has the same id and
 * creation time: ids are given out again after a restore.
 */
final class CarryOver
{
    public function __construct(
        private readonly SignInCarryOver $signIn,
        private readonly SwitchedOffCarryOver $switchedOff,
    ) {}

    /**
     * Writes to $new inside the caller's transaction; the audit entries go to
     * the connection named $connection (the same database).
     */
    public function apply(CurrentState $current, Connection $new, string $connection): CarryOverResult
    {
        $result = new CarryOverResult;
        $backup = AccessRecords::read($new);
        // Nothing in the backup gets in: there is nothing to compare.
        if ($backup->accounts === [] && $backup->tokens === [] && $backup->satellites === []) {
            return $result;
        }
        $result->notCompared = $current->unavailable;
        $now = $current->records;
        if ($result->notCompared === null && $backup->instance !== null && $now->instance !== null && $backup->instance !== $now->instance) {
            $result->notCompared = 'the current database belongs to another installation';
        }
        // A backup without a number that has nothing in common with the database
        // in use may come from another installation, as after a move. Comparing
        // would revoke all of it, so that too needs the operator's word.
        if ($result->notCompared === null && $backup->instance === null && ! $this->sharesAnything($backup, $now)) {
            $result->notCompared = 'the backup carries no installation number and shares no account, token or satellite with the current database';
        }
        if ($result->notCompared !== null) {
            return $result;
        }
        if ($backup->instance === null && $now->instance !== null) {
            InstanceIdentity::ensure($new, $now->instance);
        }

        DB::usingConnection($connection, function () use ($new, $backup, $now, $result): void {
            // What is switched off or withheld today is written to the settings, which an older backup lacks. The
            // migration that creates them runs after this and leaves a table that exists.
            if (! $new->getSchemaBuilder()->hasTable('app_settings')) {
                (require database_path('migrations/2026_11_26_100400_create_app_settings_table.php'))->up();
            }
            // Before anything asks which ways an operator has.
            $this->switchedOff->apply($new, $backup, $now, $result, fn (int $id): bool => $this->stillThere($id, $backup, $now));
            $this->revokeTokens($new, $backup, $now, $result);
            $this->lockAccounts($new, $backup, $now, $result);
        });
        $this->reportRights($backup, $now, $result);
        $this->reportWaysIn($backup, $now, AccessRecords::read($new), $result);
        $this->signIn->apply($new, $backup, $now, $result);
        $this->carryKeys($new, $backup, $now, $result);
        $this->carryAddresses($new, $backup, $now, $result);
        $this->withholdAgain($new, $backup, $now, $result);
        $this->reportNoWayIn($new, $result);

        return $result;
    }

    /** What was switched off stays off, also where nothing is left: the operator is told how to let them in. */
    private function reportNoWayIn(Connection $new, CarryOverResult $result): void
    {
        $state = AccessRecords::read($new);
        // Every account with something switched off, wherever that state comes from, and those whose new way is gone.
        $ids = array_column(array_filter([...$state->passkeys, ...$state->identities], static fn (array $way): bool => $way['off']), 'user');
        $ids = [...$ids, ...array_keys(array_filter($state->accounts, static fn (array $account): bool => $account['passwordOff'])), ...array_column($result->pendingLost, 'id')];
        sort($ids);
        foreach (array_unique($ids) as $id) {
            $account = $state->accounts[$id] ?? null;
            if ($account !== null && ! $account['locked'] && ! $this->signIn->getsInAsBackedUp($new, $state, $id)) {
                $result->noWayIn[$id] = ['id' => $id, 'username' => $account['username'], 'command' => sprintf('tesserarr:invite:recovery --id=%d', $id)];
            }
        }
    }

    /**
     * A PGP key removed or replaced since the backup may be one its owner gave
     * up, so the one of the backup never stays when today's differs:
     *
     * - today's key is taken over, to be checked again;
     * - when it cannot be taken over (unreadable, no longer encrypts, or the
     *   account was removed since, so there is none of today), mail to
     *   the account is held back until it stores a key;
     * - removed by the owner: no key.
     */
    private function carryKeys(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $schema = $new->getSchemaBuilder();
        if (! $schema->hasColumn('users', 'mail_held_at')) {
            $schema->table('users', static function (Blueprint $table): void {
                $table->timestamp('mail_held_at')->nullable();
            });
        }
        $facts = $schema->hasColumn('users', 'pgp_key_facts');
        // A backup from before keys were stored has nowhere to put one.
        $keys = $schema->hasColumn('users', 'pgp_public_key');
        foreach ($backup->accounts as $id => $account) {
            $current = $this->stillThere($id, $backup, $now) ? $now->accounts[$id] : null;
            $set = [];
            $why = null;
            if ($current === null) {
                // Its owner did not give the key up, so it is held back like one that cannot be taken over.
                if ($account['pgp'] !== null) {
                    [$set, $why] = [['pgp_public_key' => null, 'mail_held_at' => now()], 'held'];
                }
            } else {
                $held = $current['pgp'] === null && $current['held'];
                if ($current['pgp'] !== $account['pgp']) {
                    if ($current['pgp'] === null) {
                        [$set, $why] = [['pgp_public_key' => null], 'removed'];
                    } elseif ($current['usable'] && $keys) {
                        [$set, $why] = [['pgp_public_key' => $current['sealed']], $account['pgp'] === null ? 'added' : 'replaced'];
                    } else {
                        [$set, $held] = [['pgp_public_key' => null], true];
                    }
                }
                if ($held) {
                    $why = 'held';
                }
                if ($held !== $account['held']) {
                    $set['mail_held_at'] = $held ? now() : null;
                }
            }
            if (! $keys) {
                unset($set['pgp_public_key']);
            }
            if ($facts && array_key_exists('pgp_public_key', $set)) {
                $set['pgp_key_facts'] = null;
            }
            if ($set !== []) {
                $new->table('users')->where('id', $id)->update($set);
            }
            if ($why !== null) {
                $result->keys[] = ['id' => $id, 'username' => $account['username'], 'fingerprint' => $account['fingerprint'], 'why' => $why];
            }
        }
    }

    /**
     * An address replaced or removed since the backup may be one somebody else reads now, so the one of the backup
     * only counts where the database in use still has it (ADR-0034):
     *
     * - another confirmed address today is taken over;
     * - none today (removed, released, or the account removed since): none;
     * - it cannot be compared or read: not confirmed any more.
     */
    private function carryAddresses(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $clear = [];
        $take = [];
        foreach ($backup->accounts as $id => $account) {
            $current = $this->stillThere($id, $backup, $now) ? $now->accounts[$id] : null;
            $had = $account['address'];
            $has = $current['address'] ?? null;
            if ($current !== null && (! $current['addressKnown'] || $has === 'unreadable')) {
                $why = $had === null ? null : 'unconfirmed';
            } elseif ($has === null) {
                $why = $had === null ? null : 'removed';
            } elseif ($has === $had) {
                $why = null;
            } elseif (! $account['addressKnown']) {
                $why = 'unconfirmed';
            } else {
                $why = 'taken_over';
                $take[$id] = [(string) ($current['addressSealed'] ?? ''), (string) ($current['confirmedAt'] ?? '')];
            }
            if ($why === null) {
                continue;
            }
            $clear[] = $id;
            $result->addresses[] = ['id' => $id, 'username' => $account['username'], 'why' => $why];
        }
        // Where two accounts swapped, both are cleared before either gets its address of today.
        $refused = EmailConfirmation::carryOverIn($new, $clear, $take);
        foreach ($result->addresses as $key => $row) {
            if (in_array($row['id'], $refused, true)) {
                $result->addresses[$key]['why'] = 'unconfirmed';
            }
        }
    }

    /** Without a key, `mail.without_key` decides: the stricter of the two stays. */
    private function withholdAgain(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        if ($now->withholds && ! $backup->withholds) {
            $new->table('app_settings')->updateOrInsert(['key' => WithoutKeyPolicy::SETTING], ['value' => json_encode(WithoutKeyPolicy::Withhold->value)]);
            $result->withheldAgain = true;
        }
    }

    private function sharesAnything(AccessRecords $backup, AccessRecords $now): bool
    {
        foreach (array_keys($backup->accounts) as $id) {
            if ($this->stillThere($id, $backup, $now)) {
                return true;
            }
        }

        return array_intersect_assoc($backup->tokens, $now->tokens) !== []
            || array_intersect_assoc($backup->satellites, $now->satellites) !== [];
    }

    private function revokeTokens(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $satellites = [];
        // Satellites that are revoked or gone, whether or not a token of theirs is left.
        foreach ($backup->satellites as $id => $createdAt) {
            if (($now->satellites[$id] ?? null) !== $createdAt) {
                $satellites[$id] = true;
            }
        }
        if ($backup->tokens !== []) {
            $satelliteType = (new Satellite)->getMorphClass();
            $gone = $new->table('personal_access_tokens')->orderBy('id')
                ->get(['id', 'token', 'name', 'tokenable_type', 'tokenable_id', 'expires_at'])
                ->filter(fn (object $row): bool => ($now->tokens[(int) $row->id] ?? null) !== (string) $row->token);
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
                app(AuditLogger::class)->record(AuditAction::TokenRevoked, Actor::console(), (new PersonalAccessToken)->forceFill(['id' => (int) $row->id]), [
                    'label' => (string) $row->name, 'owner' => (int) $row->tokenable_id, 'after' => 'restore',
                ]);
            }
        }
        foreach (array_keys($satellites) as $id) {
            $this->revokeSatellite($new, $id, $result);
        }
    }

    private function revokeSatellite(Connection $new, int $id, CarryOverResult $result): void
    {
        if (! $new->getSchemaBuilder()->hasTable('satellites')) {
            return;
        }
        $row = $new->table('satellites')->where('id', $id)->whereNull('revoked_at')->first(['name']);
        $new->table('personal_access_tokens')->where('tokenable_type', (new Satellite)->getMorphClass())->where('tokenable_id', $id)->delete();
        if ($row === null) {
            return;
        }
        $new->table('satellites')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
        $expired = $new->getSchemaBuilder()->hasTable('satellite_jobs')
            ? $new->table('satellite_jobs')->where('satellite_id', $id)
                ->whereIn('status', [JobStatus::Queued->value, JobStatus::Claimed->value])
                ->update(['status' => JobStatus::Expired->value, 'result' => json_encode(['error' => 'revoked']), 'finished_at' => now(), 'updated_at' => now()])
            : 0;

        $result->satellites[] = ['id' => $id, 'name' => (string) $row->name];
        app(AuditLogger::class)->record(AuditAction::SatelliteRevoked, Actor::console(), (new Satellite)->forceFill(['id' => $id]), [
            'satellite' => (string) $row->name, 'jobs_expired' => $expired, 'after' => 'restore',
        ]);
    }

    private function lockAccounts(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $locked = [];
        $returned = [];
        foreach ($backup->accounts as $id => $account) {
            $row = ['id' => $id, 'username' => $account['username']];
            if (! $this->stillThere($id, $backup, $now)) {
                if (! $account['locked']) {
                    $returned[$id] = $row;
                }
            } elseif ($now->accounts[$id]['locked'] && ! $account['locked']) {
                $locked[$id] = $row;
            }
        }

        // One operator stays open when all would be locked: nobody could unlock
        // anybody in the interface. One who can sign in with what is on today,
        // else one a way has to stay on for; then one that still exists before
        // one that was removed, then the one seen last.
        $operators = array_keys(array_filter($backup->rights, static fn (array $rights): bool => in_array(Roles::OPERATOR, $rights['roles'], true)));
        $operators = array_values(array_filter($operators, static fn (int $id): bool => isset($backup->accounts[$id]) && ! $backup->accounts[$id]['locked']));
        if ($operators !== [] && array_diff($operators, array_keys($locked + $returned)) === []) {
            // Read again: the switching off has run since $backup was read, and a way it took is no way in.
            $restored = AccessRecords::read($new);
            $today = [];
            $atAll = [];
            foreach ($operators as $id) {
                $today[$id] = $this->signIn->getsInToday($new, $restored, $now, $id);
                $atAll[$id] = $this->signIn->getsInAsBackedUp($new, $restored, $id);
            }
            usort($operators, static function (int $a, int $b) use ($locked, $now, $backup, $today, $atAll): int {
                $removed = static fn (int $id): int => isset($locked[$id]) ? 0 : 1;
                $seen = static fn (int $id): int => isset($locked[$id]) ? ($now->lastSeen[$id] ?? 0) : ($backup->lastSeen[$id] ?? 0);

                return [! $today[$a], ! $atAll[$a], $removed($a), -$seen($a), $a]
                    <=> [! $today[$b], ! $atAll[$b], $removed($b), -$seen($b), $b];
            });
            $keep = $operators[0];
            $result->leftOpen[] = ['id' => $keep, 'username' => $backup->accounts[$keep]['username'], 'removed' => isset($returned[$keep])];
            unset($locked[$keep], $returned[$keep]);
        }

        foreach ([...$locked, ...$returned] as $account) {
            $new->table('users')->where('id', $account['id'])->update(['locked_at' => now()]);
            app(AuditLogger::class)->record(AuditAction::UserLocked, Actor::console(), (new User)->forceFill(['id' => $account['id']]), ['after' => 'restore']);
        }
        $result->locked = array_values($locked);
        $result->returned = array_values($returned);
    }

    /** The same id with another creation time is another account: the one of the backup is gone. */
    private function stillThere(int $id, AccessRecords $backup, AccessRecords $now): bool
    {
        return isset($now->accounts[$id]) && $now->accounts[$id]['created_at'] === $backup->accounts[$id]['created_at'];
    }

    private function reportRights(AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        foreach ($backup->rights as $id => $rights) {
            if (! isset($backup->accounts[$id]) || ! $this->stillThere($id, $backup, $now)) {
                continue;
            }
            $before = $now->rights[$id] ?? ['permissions' => [], 'roles' => []];
            if (array_diff($rights['permissions'], $before['permissions']) === []) {
                continue;
            }
            $result->rights[] = [
                'id' => $id,
                'username' => $backup->accounts[$id]['username'],
                'roles' => implode(', ', $rights['roles']),
                'before' => $before['roles'] === [] ? 'none' : implode(', ', $before['roles']),
            ];
        }
    }

    /**
     * What an account that is still there can sign in with again, and rules
     * that are back. Accounts removed since the backup are locked anyway, and a way that $restored holds as switched
     * off (ADR-0037) signs nobody in again.
     */
    private function reportWaysIn(AccessRecords $backup, AccessRecords $now, AccessRecords $restored, CarryOverResult $result): void
    {
        foreach ($backup->accounts as $id => $account) {
            if (! $this->stillThere($id, $backup, $now)) {
                continue;
            }
            $current = $now->accounts[$id];
            $name = $account['username'];
            $add = static function (string $what, string $remedy, ?string $command = null) use ($result, $id, $name): void {
                $result->returning[] = ['id' => $id, 'username' => $name, 'what' => $what, 'remedy' => $remedy, 'command' => $command];
            };
            $lock = sprintf('tesserarr:user:lock --id=%d', $id);
            $resetFactor = ['reset it on the Users page of this account under second factors, or lock the account', $lock];
            // An own factor is asked for at every sign-in (ADR-0029); without it the sign-in alone is enough again.
            if ($now->hasFactor($id) && ! $backup->hasFactor($id)) {
                $add('second factor set up since the backup is gone: signing in works without one again', 'have the account set it up again on its Account page; until then lock it', $lock);
            }
            $changed = false;
            foreach ($backup->passkeys as $key => $passkey) {
                if ($passkey['user'] === $id && ! isset($now->passkeys[$key])) {
                    $off = ($restored->passkeys[$key]['off'] ?? false) ? ': switched off for signing in, it counts as a second factor again' : '';
                    $add(sprintf('passkey "%s" removed since the backup%s', $passkey['name'], $off), ...$resetFactor);
                    $changed = true;
                }
            }
            if ($account['totp'] !== null && $account['totp'] !== $current['totp']) {
                $add('authenticator app removed or replaced since the backup', ...$resetFactor);
                $changed = true;
            }
            // Such an operator may hold nothing that the restored database asks for.
            if ($changed && in_array(Roles::OPERATOR, $backup->rights[$id]['roles'] ?? [], true)) {
                $result->factorChanged[] = ['id' => $id, 'username' => $name, 'command' => sprintf('tesserarr:invite:recovery --id=%d', $id)];
            }
            foreach ($backup->identities as $key => $identity) {
                if ($identity['user'] === $id && ! isset($now->identities[$key]) && ! ($restored->identities[$key]['off'] ?? false)) {
                    $add(
                        sprintf('sign-in identity %s unlinked since the backup', $identity['name']),
                        'the account removes it under Account > sign-in identities; until then lock it',
                        $lock,
                    );
                }
            }
            if ($account['password'] !== null && $account['password'] !== $current['password'] && ! ($restored->accounts[$id]['passwordOff'] ?? false)) {
                $add('password changed since the backup: the old one works again', 'have the account change it on its Account page; until then lock it', $lock);
            }
            $gone = count(array_diff($backup->unusedCodes[$id] ?? [], $now->unusedCodes[$id] ?? []));
            if ($gone > 0) {
                $add(sprintf('%d recovery code(s) used or replaced since the backup', $gone), 'the account makes a new set under Account > recovery codes');
            }
        }
        foreach ($backup->grants as $key => $grant) {
            $current = $now->grants[$key] ?? null;
            // Still there, and not one that a scan has switched off since.
            if ($current !== null && ($grant['orphaned'] || ! $current['orphaned'])) {
                continue;
            }
            $user = $grant['user'];
            $name = $user === null ? null : ($backup->accounts[$user]['username'] ?? null);
            $result->returning[] = [
                'id' => $user,
                'username' => $name ?? 'everybody',
                'what' => sprintf(
                    'access rule #%d on "%s" %s %s',
                    $grant['id'],
                    $grant['share'],
                    $grant['path'] === '' ? '(whole share)' : '"'.$grant['path'].'"',
                    $current === null ? 'removed since the backup' : 'switched off since the backup (its folder was gone)',
                ),
                'remedy' => 'remove the rule',
                // Numbers only: a folder or an account can carry any name, and this line is meant to be copied.
                'command' => sprintf('tesserarr:grant:set --rule=%d --remove', $grant['id']),
            ];
        }
    }
}
