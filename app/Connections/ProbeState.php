<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/** The four ways a probe ends (task 19). The value is what is stored and shown. */
enum ProbeState: string
{
    case Ok = 'ok';
    case Unauthorized = 'unauthorized';
    case Unreachable = 'unreachable';
    case Unexpected = 'unexpected';
}
