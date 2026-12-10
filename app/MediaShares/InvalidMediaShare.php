<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

use InvalidArgumentException;

/**
 * A media share (or one of its path mappings) that breaks the shape the data
 * model allows. Thrown by the model before anything is written; the message
 * names the rule, never a path.
 */
final class InvalidMediaShare extends InvalidArgumentException {}
