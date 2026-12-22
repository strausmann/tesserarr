<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

/** What is wrong with the name of a row (task 22b), if anything. A name is flagged, never numbered on its own. */
enum NameState: string
{
    case Ok = 'ok';
    /** A share with this name exists (compared without case). */
    case Taken = 'taken';
    /** Empty, too long, with control characters, or it looks like an e-mail address. */
    case Invalid = 'invalid';
    /** Another row of the same selection has the same name. */
    case DuplicateInRequest = 'duplicate_in_request';
}
