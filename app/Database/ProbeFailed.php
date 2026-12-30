<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

/**
 * BoundedProbe could not ask the database server. The message is a fixed
 * phrase, so it may reach the console and the log (DatabaseFailure).
 */
final class ProbeFailed extends RuntimeException
{
    /** @param  bool  $transient  whether another try may get an answer */
    private function __construct(string $message, public readonly bool $transient = false)
    {
        parent::__construct($message);
    }

    public static function noPipe(): self
    {
        return new self('no pipe to a process for the database probe');
    }

    public static function noProcess(): self
    {
        return new self('no process for the database probe');
    }

    /** The process ended before it answered, for example under memory pressure. */
    public static function noAnswer(): self
    {
        return new self('the database probe ended without an answer', transient: true);
    }

    /** @param  string  $class  the class name of a failure that is not the driver's */
    public static function with(string $class): self
    {
        return new self('the database probe failed with '.$class);
    }
}
