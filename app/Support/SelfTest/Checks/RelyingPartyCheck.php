<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;

/**
 * Passkeys are bound to the relying-party id: it has to be the host of
 * APP_URL or a parent domain of it, and so does the host of every origin the
 * instance accepts (passkeys.allowed_origins). Otherwise the browser refuses
 * to create or use a passkey, and the sign-in with it fails without a reason.
 * The comparison is on whole labels: "example.org" is no parent of
 * "badexample.org".
 */
final class RelyingPartyCheck implements Check
{
    public function id(): string
    {
        return 'relying_party';
    }

    public function run(): CheckResult
    {
        $rpId = strtolower(trim((string) config('passkeys.relying_party_id')));
        $host = self::hostOf((string) config('app.url'));
        if ($rpId === '' || $host === null) {
            return CheckResult::fail($this->id(), 'mismatch');
        }
        if (! self::covers($rpId, $host)) {
            return CheckResult::fail($this->id(), 'mismatch', ['rp_id' => $rpId, 'host' => $host]);
        }

        foreach ((array) config('passkeys.allowed_origins', []) as $origin) {
            $originHost = self::hostOf((string) $origin);
            if ($originHost === null || ! self::covers($rpId, $originHost)) {
                return CheckResult::fail($this->id(), 'origin_mismatch', ['rp_id' => $rpId]);
            }
        }

        $scheme = strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME));
        if ($scheme !== 'https' && $host !== 'localhost') {
            return CheckResult::warn($this->id(), 'not_https');
        }

        return CheckResult::ok($this->id(), 'ok', ['rp_id' => $rpId]);
    }

    private static function covers(string $rpId, string $host): bool
    {
        return $host === $rpId || str_ends_with($host, '.'.$rpId);
    }

    private static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
