<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

/**
 * What CarryOver found and did. Only ids and names an operator or an account
 * chose, never a token, a hash or an address.
 */
final class CarryOverResult
{
    /** Why nothing was compared; null when nothing stood in the way. worker-safe: one object per run, never shared. */
    public ?string $notCompared = null;

    /** @var list<array{id: int, name: string, owner: int}> API tokens removed again. worker-safe: one object per run, never shared. */
    public array $accesses = [];

    /** @var list<array{id: int, name: string}> satellites revoked again. worker-safe: one object per run, never shared. */
    public array $satellites = [];

    /** @var list<array{id: int, username: string}> accounts locked again. worker-safe: one object per run, never shared. */
    public array $locked = [];

    /** @var list<array{id: int, username: string}> accounts removed since the backup, back and locked. worker-safe: one object per run, never shared. */
    public array $returned = [];

    /** @var list<array{id: int, username: string, removed: bool}> the operator left open so that somebody can run the instance. worker-safe: one object per run, never shared. */
    public array $leftOpen = [];

    /** @var list<array{id: int, username: string, roles: string, before: string}> rights the backup gives back, not changed. worker-safe: one object per run, never shared. */
    public array $rights = [];

    /** @var list<array{id: int|null, username: string, what: string, remedy: string}> ways in the backup gives back, not changed. worker-safe: one object per run, never shared. */
    public array $returning = [];

    /**
     * @return array<string, mixed> for the audit log
     */
    public function toContext(): array
    {
        $ids = static fn (array $rows): array => array_values(array_map(static fn (array $row): int => $row['id'], $rows));

        return [
            'compared' => $this->notCompared === null,
            'accesses_revoked' => $ids($this->accesses),
            'satellites_revoked' => $ids($this->satellites),
            'accounts_locked' => $ids($this->locked),
            'accounts_returned' => $ids($this->returned),
            'operators_left_open' => $ids($this->leftOpen),
            'rights_regained' => $ids($this->rights),
            'accounts_to_check' => array_values(array_unique(array_filter(array_column($this->returning, 'id'), static fn (?int $id): bool => $id !== null))),
        ];
    }
}
