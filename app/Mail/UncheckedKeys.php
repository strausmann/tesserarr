<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Privacy\PiiEncrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * Stored keys of which nothing is noted yet (users.pgp_key_facts is null): after the upgrade that added the column,
 * or when a check did not come to an end. The scheduler checks a few at a time. A check without a result leaves the
 * account as it was, for a later run; the order is random, so that such a key does not keep the others waiting.
 */
final class UncheckedKeys
{
    /** How long one run goes on starting checks. */
    public const BUDGET_SECONDS = 30;

    /** How many accounts one run looks at, at most. */
    private const PER_RUN = 100;

    public function __construct(private readonly ConnectionInterface $db, private readonly PiiEncrypter $encrypter) {}

    /** Returns how many accounts got their facts. */
    public function check(): int
    {
        $started = time();
        $noted = 0;
        $accounts = $this->db->table('users')->whereNotNull('pgp_public_key')->whereNull('pgp_key_facts')
            ->inRandomOrder()->limit(self::PER_RUN)->pluck('pgp_public_key', 'id');

        foreach ($accounts as $id => $stored) {
            if (time() - $started >= self::BUDGET_SECONDS) {
                break;
            }
            try {
                $armored = $this->encrypter->decrypt((string) $stored);
            } catch (DecryptException) {
                // The self-test names the column; here the account, for the operator.
                Log::warning('A stored public key cannot be decrypted; it stays unchecked.', ['account' => (int) $id]);

                continue;
            }
            $facts = RecipientKey::factsOf($armored);
            if ($facts !== null && $this->record((int) $id, (string) $stored, $facts)) {
                $noted++;
            }
        }

        return $noted;
    }

    /**
     * Notes $facts, unless the stored key is no longer the one that was checked: its owner replaced or removed it
     * meanwhile, or a key rotation wrote it anew (a later run takes it up again).
     */
    public function record(int $account, #[SensitiveParameter] string $stored, KeyFacts $facts): bool
    {
        return $this->db->table('users')->where('id', $account)->where('pgp_public_key', $stored)->whereNull('pgp_key_facts')
            ->update(['pgp_key_facts' => $this->encrypter->encrypt((string) json_encode($facts->toArray()))]) === 1;
    }
}
