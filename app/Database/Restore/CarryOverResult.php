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

    /** @var list<string> methods and providers switched off again. worker-safe: one object per run, never shared. */
    public array $switchedOff = [];

    /** @var list<int> ids of those providers, for the log. worker-safe: one object per run, never shared. */
    public array $providersOff = [];

    /** @var list<string> names of those methods, for the log. worker-safe: one object per run, never shared. */
    public array $methodsOff = [];

    /** @var list<string> methods and providers that stay on so that an operator gets in. worker-safe: one object per run, never shared. */
    public array $keptOn = [];

    /** Set when no active operator can sign in: the command that changes that. worker-safe: one object per run, never shared. */
    public ?string $wayBack = null;

    /** @var list<string> second factor rules the backup loosens, not changed. worker-safe: one object per run, never shared. */
    public array $loosened = [];

    /** @var list<array{id: int|null, username: string, what: string, remedy: string, command: string|null}> ways in the backup gives back, not changed. worker-safe: one object per run, never shared. */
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
            'providers_disabled' => $this->providersOff,
            'methods_disabled' => $this->methodsOff,
            'kept_enabled' => $this->keptOn,
            'no_operator_gets_in' => $this->wayBack !== null,
            'rules_loosened' => count($this->loosened),
            'rights_regained' => $ids($this->rights),
            'accounts_to_check' => array_values(array_unique(array_filter(array_column($this->returning, 'id'), static fn (?int $id): bool => $id !== null))),
        ];
    }
}
