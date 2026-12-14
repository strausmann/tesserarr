<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use InvalidArgumentException;

/** A folder entry that cannot be indexed: a path that is not clean, a number out of range. Never carries the value. */
final class InvalidIndexEntry extends InvalidArgumentException {}
