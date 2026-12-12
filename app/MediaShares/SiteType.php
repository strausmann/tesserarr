<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/** Where a media share's files are: on the central server, or behind a satellite. */
enum SiteType: string
{
    case Central = 'central';
    case Satellite = 'satellite';
}
