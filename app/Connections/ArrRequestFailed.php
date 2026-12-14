<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use RuntimeException;

/**
 * A Sonarr, Radarr or Prowlarr could not be read (task 20). `errorClass` is a
 * class of ProbeResult::ERROR_CLASSES. The message never carries what the
 * service said or the address, and the transport error that caused it is not
 * kept as `previous`: its text holds the address.
 */
final class ArrRequestFailed extends RuntimeException
{
    public function __construct(public readonly string $errorClass)
    {
        parent::__construct('The service could not be read ('.$errorClass.').');
    }
}
