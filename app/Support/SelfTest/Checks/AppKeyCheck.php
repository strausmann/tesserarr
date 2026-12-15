<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Encryption\Encrypter;

/** APP_KEY is set and fits the cipher: sessions and the encrypted cookie depend on it. */
final class AppKeyCheck implements Check
{
    public function id(): string
    {
        return 'app_key';
    }

    public function run(): CheckResult
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            return CheckResult::fail($this->id(), 'missing');
        }
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true) ?: '';
        }

        return Encrypter::supported($key, (string) config('app.cipher'))
            ? CheckResult::ok($this->id())
            : CheckResult::fail($this->id(), 'invalid');
    }
}
