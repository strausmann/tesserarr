<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use RuntimeException;

/**
 * An external address a connection may not have (task 22c). `reason` is one word; the message never repeats what
 * was typed, because the text may hold a password.
 */
final class InvalidExternalAddress extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The external address of a connection must be a plain http or https address (refused: '.$reason.').');
    }
}
