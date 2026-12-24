<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A step of "Test all" begins: the same message as ConnectionTestProgress, sent at once, from the step. A queued
 * announcement would be served after the step that is running, when the row is no longer being tested. Reverb is given
 * a second at most (config/broadcasting.php), and ConnectionTestRun leaves the announcements of a run out once one
 * failed, so a Reverb that does not answer costs a run one second, not one second a step.
 */
final class ConnectionTestStepStarted extends ConnectionTestProgress implements ShouldBroadcastNow {}
