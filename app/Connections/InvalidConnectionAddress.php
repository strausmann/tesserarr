<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use RuntimeException;

/**
 * An address a connection may not have (task 19). `reason` is one word; the
 * message never repeats what was typed, because the text may hold a key.
 */
final class InvalidConnectionAddress extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The address of a connection must be a plain http or https address (refused: '.$reason.').');
    }
}
