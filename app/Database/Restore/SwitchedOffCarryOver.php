<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use Illuminate\Database\Connection;

/**
 * The ways to sign in a recovery switched off (ADR-0037), across a restore
 * (ADR-0034). Nothing is ever switched on again:
 *
 * - switched off today or in the backup stays switched off;
 * - where the account was recovered since the backup, a way of the backup it no
 *   longer has today is switched off as well (it was removed or replaced);
 * - a new way still waiting for the second factor today keeps waiting, where
 *   the backup holds it.
 */
final class SwitchedOffCarryOver
{
    /**
     * Runs inside the caller's transaction, with the restored database as the default connection, and before
     * anything asks which ways an operator has.
     *
     * @param  callable(int): bool  $stillThere  whether an account of the backup is the same one today
     */
    public function apply(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result, callable $stillThere): void
    {
        $schema = $new->getSchemaBuilder();
        if (! $schema->hasTable('users') || ! $schema->hasTable('passkeys') || ! $schema->hasTable('identities')) {
            return;
        }
        // An older backup has no columns for it; the migration that runs after the restore leaves those that exist.
        (require database_path('migrations/2026_12_31_200000_add_disabled_sign_ins.php'))->up();

        foreach ($backup->accounts as $id => $account) {
            if (! $stillThere($id)) {
                // Removed since the backup: it comes back locked, what was switched off in it stays.
                continue;
            }
            $current = $now->accounts[$id];
            $recovered = $current['recoveredAt'] !== null && $current['recoveredAt'] !== $account['recoveredAt'];
            $count = $this->switchOffPassword($new, $id, $account, $current, $recovered);
            $count += $this->switchOff($new, 'passkeys', $id, $backup->passkeys, $now->passkeys, $recovered);
            $count += $this->switchOff($new, 'identities', $id, $backup->identities, $now->identities, $recovered);
            $waits = $this->carryPending($new, $id, $account, $current, $backup);
            if ($count > 0) {
                $result->signInsOff[] = ['id' => $id, 'username' => $account['username'], 'count' => $count];
            }
            if ($waits === false) {
                $result->pendingLost[] = ['id' => $id, 'username' => $account['username']];
            }
            if ($count > 0 || $waits !== null || $recovered) {
                $new->table('users')->where('id', $id)->update(['recovery_review_at' => now()] + ($recovered ? ['recovered_at' => $current['recoveredAt']] : []));
            }
        }
    }

    /**
     * @param  array{password: ?string, passwordOff: bool}  $account
     * @param  array{password: ?string, passwordOff: bool}  $current
     */
    private function switchOffPassword(Connection $new, int $id, array $account, array $current, bool $recovered): int
    {
        if ($account['password'] === null || $account['passwordOff']) {
            return 0;
        }
        if (! $current['passwordOff'] && ! ($recovered && $current['password'] !== $account['password'])) {
            return 0;
        }

        return $new->table('users')->where('id', $id)->update(['password_disabled_at' => now()]);
    }

    /**
     * @param  array<string, array{user: int, id: int, off: bool}>  $backup
     * @param  array<string, array{user: int, id: int, off: bool}>  $now
     */
    private function switchOff(Connection $new, string $table, int $user, array $backup, array $now, bool $recovered): int
    {
        $ids = [];
        foreach ($backup as $key => $way) {
            if ($way['user'] !== $user || $way['off']) {
                continue;
            }
            if (isset($now[$key]) ? $now[$key]['off'] : $recovered) {
                $ids[] = $way['id'];
            }
        }

        return $ids === [] ? 0 : $new->table($table)->whereIn('id', $ids)->update(['disabled_at' => now()]);
    }

    /**
     * The note of today replaces the one of the backup.
     *
     * @param  array{password: ?string, pending: array{way: string, identity: ?string}|null}  $account
     * @param  array{password: ?string, pending: array{way: string, identity: ?string}|null}  $current
     * @return bool|null true where the new way still waits, false where the backup does not hold it, null without a note
     */
    private function carryPending(Connection $new, int $id, array $account, array $current, AccessRecords $backup): ?bool
    {
        $pending = $current['pending'];
        $note = null;
        if ($pending !== null) {
            if ($pending['way'] === 'password' && $account['password'] !== null && $account['password'] === $current['password']) {
                $note = ['way' => 'password', 'id' => null];
            } elseif ($pending['identity'] !== null && isset($backup->identities[$pending['identity']])) {
                $note = ['way' => 'identity', 'id' => $backup->identities[$pending['identity']]['id']];
            }
        }
        $new->table('users')->where('id', $id)->update(['recovery_pending' => $note === null ? null : json_encode($note)]);

        return $pending === null ? null : $note !== null;
    }
}
