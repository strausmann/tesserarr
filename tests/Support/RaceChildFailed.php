<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** A child of AdvisoryBarrier::race() ended before it reached the barrier: a defect, not a slow machine. */
final class RaceChildFailed extends RuntimeException {}
