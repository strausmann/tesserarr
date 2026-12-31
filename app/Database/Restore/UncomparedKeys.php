<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Mail\WithoutKeyPolicy;
use App\Privacy\EmailConfirmation;
use Illuminate\Database\Connection;

/**
 * The PGP keys of a restored database that was not compared with the one in
 * use (ADR-0034): the keys of the backup apply, and nothing says whether one
 * was given up since. Each is marked as not checked.
 */
final readonly class UncomparedKeys
{
    private function __construct(
        public int $with,
        public int $without,
        private WithoutKeyPolicy $withoutKey,
        public int $addresses,
    ) {}

    /** Runs inside the caller's transaction; null where the database holds no accounts. */
    public static function mark(Connection $db): ?self
    {
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable('users')) {
            return null;
        }
        $with = 0;
        if ($schema->hasColumn('users', 'pgp_public_key')) {
            $with = $db->table('users')->whereNotNull('pgp_public_key')->count();
            if ($schema->hasColumn('users', 'pgp_key_facts')) {
                $db->table('users')->whereNotNull('pgp_public_key')->update(['pgp_key_facts' => null]);
            }
        }
        $stored = $schema->hasTable('app_settings') ? $db->table('app_settings')->where('key', WithoutKeyPolicy::SETTING)->value('value') : null;
        $value = is_string($stored) ? json_decode($stored, true) : null;

        return new self(
            $with,
            $db->table('users')->count() - $with,
            (is_string($value) ? WithoutKeyPolicy::tryFrom($value) : null) ?? WithoutKeyPolicy::SendPlain,
            EmailConfirmation::unconfirmAllIn($db),
        );
    }

    /** @return list<string> */
    public function lines(bool $preview): array
    {
        $lines = [
            sprintf(
                'PGP keys were not compared: those of the backup %s, also one its owner replaced or removed since. Accounts with a key: %d, without: %d. Check them by hand.',
                $preview ? 'would apply' : 'apply',
                $this->with,
                $this->without,
            ),
            sprintf('Keys %s marked as not checked. Mail without a key follows mail.without_key: %s.', $preview ? 'would be' : 'are', $this->withoutKey->value),
        ];
        if ($this->addresses > 0) {
            $lines[] = sprintf(
                'Account addresses were not compared: %d %s confirmed any more. Their owners have to confirm an address again.',
                $this->addresses,
                $preview ? 'would not be' : 'are not',
            );
        }

        return $lines;
    }
}
