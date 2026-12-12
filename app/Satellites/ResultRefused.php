<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use RuntimeException;

/** A result a satellite sent that the job cannot take. The message is the reason code. */
final class ResultRefused extends RuntimeException
{
    /** No such job of this satellite (an unknown id, or another satellite's): 404. */
    public const NOT_FOUND = 'not_found';

    /** The job is not claimed, or is final with another status: 409. */
    public const CONFLICT = 'conflict';

    /**
     * @param  self::NOT_FOUND|self::CONFLICT  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
