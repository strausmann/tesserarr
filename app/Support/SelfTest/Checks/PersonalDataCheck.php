<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Privacy\BlindIndex;
use App\Privacy\PiiEncrypter;
use App\Privacy\PiiKeyRefused;
use App\Privacy\PiiKeys;
use App\Privacy\PiiRotation;
use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;

/**
 * TESSERARR_PII_KEY (or a previous one) opens the stored personal data, and
 * the blind index key (or the previous one) finds the stored addresses. The
 * columns are those of the rotation. Only the column is named, never a value.
 */
final class PersonalDataCheck implements Check
{
    public function __construct(
        private readonly ConnectionInterface $db,
    ) {}

    public function id(): string
    {
        return 'personal_data';
    }

    public function run(): CheckResult
    {
        // Refused keys are a result of this check, so they are read here and not injected.
        $appKey = config('app.key');
        try {
            $keys = PiiKeys::fromConfig((array) config('tesserarr.pii'), is_string($appKey) ? $appKey : null);
        } catch (PiiKeyRefused $refused) {
            return CheckResult::fail($this->id(), 'keys_refused', ['reason' => $refused->reason]);
        }
        $pii = new PiiEncrypter($keys);

        $count = 0;
        foreach (PiiRotation::COLUMNS as $table => $columns) {
            $select = ['id', ...array_keys($columns), ...array_values(array_filter($columns))];
            foreach ($this->db->table($table)->select($select)->lazyById(PiiRotation::BATCH) as $row) {
                foreach ($columns as $column => $index) {
                    $payload = $row->{$column};
                    if (! is_string($payload)) {
                        continue;
                    }
                    try {
                        $plain = $pii->decrypt($payload);
                    } catch (DecryptException) {
                        return CheckResult::fail($this->id(), 'unreadable', ['column' => "{$table}.{$column}"]);
                    }
                    $stored = $index === null ? null : $row->{$index};
                    if (is_string($stored) && ! in_array($stored, BlindIndex::candidates($plain), true)) {
                        return CheckResult::fail($this->id(), 'index_mismatch', ['column' => "{$table}.{$index}"]);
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
