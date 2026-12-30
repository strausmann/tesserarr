<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Encryption\Encrypter;
use Laravel\Fortify\Fortify;

/**
 * APP_KEY (or a previous one) opens what is stored with it. AppKeyCheck only
 * looks at the shape of the key; after a restore with another `.env` the key
 * is well-formed and opens nothing. Every stored value is tried: one that a
 * person entered again must not hide the others. Only the column is named,
 * never a value.
 */
final class StoredSecretsCheck implements Check
{
    /** Table => columns written with APP_KEY. */
    private const COLUMNS = [
        'connections' => ['api_key'],
        'oidc_providers' => ['client_secret'],
        'users' => ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_pending_secret'],
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function id(): string
    {
        return 'stored_secrets';
    }

    public function run(): CheckResult
    {
        $count = 0;
        foreach (self::COLUMNS as $table => $columns) {
            /** @var Encrypter $encrypter */
            $encrypter = $table === 'users' ? Fortify::currentEncrypter() : app('encrypter');

            foreach ($columns as $column) {
                foreach ($this->db->table($table)->whereNotNull($column)->select(['id', $column])->lazyById(200) as $row) {
                    try {
                        $encrypter->decryptString((string) $row->{$column});
                    } catch (DecryptException) {
                        return CheckResult::fail($this->id(), 'unreadable', ['column' => "{$table}.{$column}"]);
                    }
                    $count++;
                }
            }
        }

        return $count === 0
            ? CheckResult::ok($this->id(), 'nothing')
            : CheckResult::ok($this->id(), 'ok', ['count' => $count]);
    }
}
