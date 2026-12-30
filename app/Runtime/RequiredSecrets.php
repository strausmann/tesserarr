<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Config\Repository;

/**
 * The secrets an operator writes into .env (deploy/env.example). One that is
 * empty or still `CHANGE_ME` would otherwise be used as it stands, and a
 * database initialised with such a password keeps it.
 */
final class RequiredSecrets
{
    public const PLACEHOLDER = 'CHANGE_ME';

    /**
     * @return list<string> the variables that are empty or still the placeholder
     */
    public static function unset(Repository $config): array
    {
        $values = [
            'APP_KEY' => $config->get('app.key'),
            'TESSERARR_PII_KEY' => $config->get('tesserarr.pii.key'),
            'TESSERARR_BLIND_INDEX_KEY' => $config->get('tesserarr.pii.blind_index_key'),
        ];
        $database = 'database.connections.'.$config->get('database.default');
        if ($config->get($database.'.driver') === 'pgsql' && ! $config->get($database.'.url')) {
            $values['DB_PASSWORD'] = $config->get($database.'.password');
        }
        if ($config->get('broadcasting.default') === 'reverb') {
            $values['REVERB_APP_ID'] = $config->get('broadcasting.connections.reverb.app_id');
            $values['REVERB_APP_KEY'] = $config->get('broadcasting.connections.reverb.key');
            $values['REVERB_APP_SECRET'] = $config->get('broadcasting.connections.reverb.secret');
        }

        return array_keys(array_filter(
            $values,
            static fn (mixed $value): bool => ! is_string($value) || trim($value) === '' || trim($value) === self::PLACEHOLDER,
        ));
    }
}
