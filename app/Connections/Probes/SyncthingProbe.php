<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use App\Connections\ConnectionKind;

/** The version of a Syncthing (task 19): see ConnectionKind::Syncthing->versionPath(). */
final class SyncthingProbe extends HttpProbe
{
    protected function kind(): ConnectionKind
    {
        return ConnectionKind::Syncthing;
    }
}
