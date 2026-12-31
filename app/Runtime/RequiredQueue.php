<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Config\Repository;

/**
 * The queue of the central instance is the database of the application, and no
 * other: a mail or a job is written in the transaction of its cause
 * (App\Mail\OutgoingMail::queueWithin), and the workers of the image, the
 * self-test and the removal of an account read that table. A satellite has no
 * queue (RoleBoot).
 */
final class RequiredQueue
{
    /** What is wrong with the configured queue, or null. */
    public static function problem(Repository $config): ?string
    {
        if ($config->get('queue.default') !== 'database') {
            return 'QUEUE_CONNECTION must be database: remove the variable or set it to database.';
        }
        $connection = $config->get('queue.connections.database.connection');
        if ($connection !== null && $connection !== '' && $connection !== $config->get('database.default')) {
            return 'The queue must be in the database of the application: remove DB_QUEUE_CONNECTION.';
        }

        return null;
    }
}
