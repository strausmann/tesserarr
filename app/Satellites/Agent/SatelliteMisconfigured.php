<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use RuntimeException;

/** The satellite is set up wrongly. The message names the setting, never its value. */
final class SatelliteMisconfigured extends RuntimeException {}
