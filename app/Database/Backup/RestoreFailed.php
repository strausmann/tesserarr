<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use RuntimeException;

/**
 * A backup could not be read. The message is safe for the console and the log.
 */
final class RestoreFailed extends RuntimeException {}
