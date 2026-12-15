<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

interface Check
{
    /** The id of the check; it keys the translations ("selftest.<id>.…"). */
    public function id(): string;

    public function run(): CheckResult;
}
