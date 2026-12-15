<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use RuntimeException;

/**
 * What AddressParts refuses, as one word. The message never repeats the text: it may hold a secret. The two
 * address classes turn it into their own refusal (InvalidConnectionAddress, InvalidExternalAddress).
 */
final class InvalidAddressParts extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('An address was refused ('.$reason.').');
    }
}
