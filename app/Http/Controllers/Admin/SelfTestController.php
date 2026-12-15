<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\SelfTest\SelfTest;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The self-test page (task 23, Status.dc.html): the same checks as
 * `artisan tesserarr:selftest`, run when the page is opened or asked again.
 * Needs `status.view` (route `can:`). Reading changes nothing; the answers
 * carry codes, numbers and the translated sentence, never an address, a path or
 * a message of the system underneath (CheckResult).
 */
final class SelfTestController extends Controller
{
    public function __invoke(SelfTest $checks): Response
    {
        $report = $checks->run();

        return Inertia::render('admin/SelfTest', [
            'status' => $report->status()->value,
            'checks' => array_map(
                static fn (array $check) => [
                    'id' => $check['id'],
                    'status' => $check['status'],
                    'code' => $check['code'],
                    'params' => (object) $check['params'],
                ],
                $report->toArray()['checks'],
            ),
            'checked_at' => now()->toIso8601String(),
        ]);
    }
}
