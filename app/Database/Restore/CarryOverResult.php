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

    /** @var list<array{what: string, why: 'off'|'removed'|'issuer'}> methods and providers switched off, with their names, for the output only. worker-safe: one object per run, never shared. */
    public array $switchedOff = [];

    /** @var list<int> ids of those providers, for the log. worker-safe: one object per run, never shared. */
    public array $providersOff = [];

    /** @var list<string> fixed words of those methods, for the log. worker-safe: one object per run, never shared. */
    public array $methodsOff = [];

    /** @var list<array{what: string, why: 'off'|'removed'|'issuer'}> what stays on so that an operator gets in, with names, for the output only. worker-safe: one object per run, never shared. */
    public array $keptOn = [];

    /** @var list<int> ids of the providers that stay on, for the log. worker-safe: one object per run, never shared. */
    public array $providersKept = [];

    /** @var list<string> fixed words of the methods that stay on, for the log. worker-safe: one object per run, never shared. */
    public array $methodsKept = [];

    /** Set when no active operator can sign in: the command that changes that. worker-safe: one object per run, never shared. */
    public ?string $wayBack = null;

    /**
     * What happened to PGP keys: the one of the backup taken out (`removed` by its owner), today's
     * taken over (`replaced`, `added`), or mail to the account held back (`held`).
     *
     * @var list<array{id: int, username: string, fingerprint: ?string, why: 'removed'|'replaced'|'added'|'held'}> worker-safe: one object per run, never shared.
     */
    public array $keys = [];

    /**
     * Account addresses that did not stay as the backup holds them: today's one (`taken_over`), none because there is
     * none today (`removed`), or not confirmed any more because it could not be compared (`unconfirmed`).
     *
     * @var list<array{id: int, username: string, why: 'taken_over'|'removed'|'unconfirmed'}> worker-safe: one object per run, never shared.
     */
    public array $addresses = [];

    /** @var list<array{id: int, username: string, count: int}> ways to sign in of the backup that stay switched off (ADR-0037). worker-safe: one object per run, never shared. */
    public array $signInsOff = [];

    /** @var list<array{id: int, username: string, count: int}> ways allowed again since the backup, switched off again. worker-safe: one object per run, never shared. */
    public array $allowedSince = [];

    /** @var list<array{id: int, username: string}> accounts whose new way of a recovery is not in the backup. worker-safe: one object per run, never shared. */
    public array $pendingLost = [];

    /** @var array<int, array{id: int, username: string, command: string}> accounts left without a way to sign in. worker-safe: one object per run, never shared. */
    public array $noWayIn = [];

    /** Mail without a PGP key is withheld again. worker-safe: one object per run, never shared. */
    public bool $withheldAgain = false;

    /** @var list<array{id: int, username: string, command: string}> operators whose passkey or app of the backup is no longer the current one. worker-safe: one object per run, never shared. */
    public array $factorChanged = [];

    /** @var list<string> second factor rules the backup loosens, not changed. worker-safe: one object per run, never shared. */
    public array $loosened = [];

    /** @var list<array{id: int|null, username: string, what: string, remedy: string, command: string|null}> ways in the backup gives back, not changed. worker-safe: one object per run, never shared. */
    public array $returning = [];

    /** @return list<int> */
    private function addressIds(string $why): array
    {
        return array_column(array_filter($this->addresses, static fn (array $row): bool => $row['why'] === $why), 'id');
    }

    /** @return list<int> */
    private function keyIds(string ...$why): array
    {
        return array_column(array_filter($this->keys, static fn (array $row): bool => in_array($row['why'], $why, true)), 'id');
    }

    /**
     * Numbers and fixed words only: the log refuses anything that looks like an
     * address, and a provider may be called like one.
     *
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
            'providers_kept' => $this->providersKept,
            'methods_kept' => $this->methodsKept,
            'no_operator_gets_in' => $this->wayBack !== null,
            'pgp_removed' => $this->keyIds('removed'),
            'pgp_taken_over' => $this->keyIds('replaced', 'added'),
            'mail_held' => $this->keyIds('held'),
            'address_taken_over' => $this->addressIds('taken_over'),
            'address_removed' => $this->addressIds('removed'),
            'address_unconfirmed' => $this->addressIds('unconfirmed'),
            'mail_withheld_again' => $this->withheldAgain,
            'sign_ins_switched_off' => $ids($this->signInsOff),
            'sign_ins_allowed_since' => $ids($this->allowedSince),
            'recovery_way_missing' => $ids($this->pendingLost),
            'no_way_in' => array_keys($this->noWayIn),
            'rules_loosened' => count($this->loosened),
            'rights_regained' => $ids($this->rights),
            'accounts_to_check' => array_values(array_unique(array_filter(array_column($this->returning, 'id'), static fn (?int $id): bool => $id !== null))),
        ];
    }
}
