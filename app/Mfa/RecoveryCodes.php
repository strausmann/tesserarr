<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * The recovery codes of an account (Spec 9.3): ten at a time, in the form
 * `xxxxx-xxxxx`, shown once, stored as a hash only, each usable once, a new
 * set makes the old one invalid. Replaces Fortify's codes (eight, encrypted,
 * readable again at any time).
 *
 * An account holds one set (Account.dc.html and User-Detail.dc.html show one
 * count and one button). `factor` and `factor_ref` record which second factor
 * the set was made with; the set lasts while the account has a second factor
 * and is deleted with the last one (forget()).
 *
 * The hash is an HMAC-SHA256 with a key derived from APP_KEY, not bcrypt: a
 * code is 10 characters from 31 (about 49 bits of chance), which no offline
 * guessing reaches, and a challenge would otherwise check ten bcrypt hashes
 * per attempt. The keyed hash also finds the code in one indexed query, and a
 * copy of the table alone cannot test a guess. A key rotated with
 * APP_PREVIOUS_KEYS keeps them usable; replacing APP_KEY without it makes
 * them unusable (documented in install/configuration and admin/mfa).
 */
final class RecoveryCodes
{
    public const COUNT = 10;

    public const FACTORS = ['totp', 'passkey'];

    /** No 0/o, 1/l/i: a code is copied from paper. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const HALF = 5;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * A new set of COUNT codes for $user; the codes of the old set stop
     * working. Returns the plain codes, which are never stored and never
     * shown again.
     *
     * @return list<string>
     */
    public function regenerate(User $user, string $factor, string $factorRef, ?Actor $by = null): array
    {
        if (! in_array($factor, self::FACTORS, true) || $factorRef === '' || strlen($factorRef) > 64) {
            throw new InvalidArgumentException('A recovery code set belongs to a totp or passkey factor.');
        }
        $codes = [];
        while (count($codes) < self::COUNT) {
            $codes[self::newCode()] = true;
        }
        $codes = array_keys($codes);

        $this->db->transaction(function () use ($user, $factor, $factorRef, $codes, $by): void {
            // Two regenerations of one account at once: without a lock both
            // DELETEs can run against the old rows, the second skips the set the
            // first inserted, and two sets stay valid (Codex review). The account
            // row serialises them.
            $this->db->table('users')->where('id', $user->getKey())->lockForUpdate()->value('id');
            // One set per account: the previous one goes, used codes included.
            $this->db->table('recovery_codes')->where('user_id', $user->getKey())->delete();
            $now = now();
            $this->db->table('recovery_codes')->insert(array_map(fn (string $code) => [
                'user_id' => $user->getKey(),
                'factor' => $factor,
                'factor_ref' => $factorRef,
                'code_hash' => self::hash($code),
                'used_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $codes));
            $this->audit->record(AuditAction::RecoveryCodesGenerated, $by ?? Actor::user($user), $user, ['factor' => $factor]);
        });

        return $codes;
    }

    /**
     * Uses $code of $user up: true exactly once for a code of the current
     * set, also when two requests try it at the same moment (one conditional
     * update). Every use is logged.
     */
    public function consume(User $user, #[\SensitiveParameter] string $code): bool
    {
        $canonical = self::canonical($code);
        if ($canonical === null) {
            return false;
        }

        return $this->db->transaction(function () use ($user, $canonical): bool {
            $used = $this->db->table('recovery_codes')
                ->where('user_id', $user->getKey())
                ->whereIn('code_hash', self::hashes($canonical))
                ->whereNull('used_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            if ($used !== 1) {
                return false;
            }
            $this->audit->record(AuditAction::RecoveryCodeUsed, Actor::user($user), $user, ['left' => $this->remaining($user)]);

            return true;
        });
    }

    /** How many codes of the current set are still unused. */
    public function remaining(User $user): int
    {
        return $this->db->table('recovery_codes')->where('user_id', $user->getKey())->whereNull('used_at')->count();
    }

    /** Whether the account has a set at all (used up or not). */
    public function exists(User $user): bool
    {
        return $this->db->table('recovery_codes')->where('user_id', $user->getKey())->exists();
    }

    /** Deletes the set of $user (its last second factor is gone). */
    public function forget(User $user): void
    {
        $this->db->table('recovery_codes')->where('user_id', $user->getKey())->delete();
    }

    /** `xxxxx-xxxxx`, lower case, from ALPHABET. */
    private static function newCode(): string
    {
        $chars = '';
        for ($i = 0; $i < 2 * self::HALF; $i++) {
            $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($chars, 0, self::HALF).'-'.substr($chars, self::HALF);
    }

    /**
     * The code as stored: lower case, with the dash, whitespace and dashes
     * the person typed removed first. Null for anything that cannot be a code.
     */
    private static function canonical(string $code): ?string
    {
        $plain = strtolower((string) preg_replace('/[\s\-]+/', '', $code));
        if (strlen($plain) !== 2 * self::HALF || strspn($plain, self::ALPHABET) !== strlen($plain)) {
            return null;
        }

        return substr($plain, 0, self::HALF).'-'.substr($plain, self::HALF);
    }

    private static function hash(string $code, ?string $appKey = null): string
    {
        return hash_hmac('sha256', $code, hash_hmac('sha256', 'tesserarr.recovery-codes', $appKey ?? (string) config('app.key')));
    }

    /**
     * The hash of $code under APP_KEY and under every key of
     * APP_PREVIOUS_KEYS: a gentle key rotation keeps the codes usable, as it
     * keeps sessions and TOTP secrets readable (review round 1, M6). A new
     * set is always made with the current key.
     *
     * @return list<string>
     */
    private static function hashes(string $code): array
    {
        $previous = array_filter((array) config('app.previous_keys', []), fn ($key) => is_string($key) && $key !== '');

        return array_values(array_unique([self::hash($code), ...array_map(fn (string $key) => self::hash($code, $key), $previous)]));
    }
}
