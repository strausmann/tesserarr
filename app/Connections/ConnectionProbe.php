<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * Asks one service for its version (task 19). The result has four states and
 * no text of the other side; see ProbeResult.
 */
interface ConnectionProbe
{
    public function probe(Connection $connection): ProbeResult;
}
