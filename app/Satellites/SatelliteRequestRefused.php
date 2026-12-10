<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use InvalidArgumentException;

/**
 * A satellite request that cannot be carried out as asked. The message is the
 * reason code.
 */
final class SatelliteRequestRefused extends InvalidArgumentException
{
    /** The actor does not hold `satellites.manage` (and is not the operator's console). */
    public const PERMISSION = 'permission';

    /** Empty, too long or with control characters. */
    public const NAME = 'name';

    /** A satellite of this name exists already (without regard to case). */
    public const NAME_TAKEN = 'name_taken';

    /**
     * @param  self::PERMISSION|self::NAME|self::NAME_TAKEN  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
