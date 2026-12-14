<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use App\Connections\ConnectionKind;

/** The version of a Radarr (task 19): see ConnectionKind::Radarr->versionPath(). */
final class RadarrProbe extends HttpProbe
{
    protected function kind(): ConnectionKind
    {
        return ConnectionKind::Radarr;
    }
}
