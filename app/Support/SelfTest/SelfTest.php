<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

use App\Support\SelfTest\Checks\AppKeyCheck;
use App\Support\SelfTest\Checks\DatabaseCheck;
use App\Support\SelfTest\Checks\HstsCheck;
use App\Support\SelfTest\Checks\HttpsCheck;
use App\Support\SelfTest\Checks\MigrationsCheck;
use App\Support\SelfTest\Checks\PersonalDataCheck;
use App\Support\SelfTest\Checks\ProxyCheck;
use App\Support\SelfTest\Checks\RelyingPartyCheck;
use App\Support\SelfTest\Checks\ReverbCheck;
use App\Support\SelfTest\Checks\SchedulerCheck;
use App\Support\SelfTest\Checks\StorageCheck;
use App\Support\SelfTest\Checks\StoredSecretsCheck;
use App\Support\SelfTest\Checks\TimeboxCheck;
use App\Support\SelfTest\Checks\WorkerCheck;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Runs the checks of the self-test (task 23): the console command, the health
 * command of a container and the page of the operator all use it. A check that
 * throws is a failure of that check ("error"), never a failure of the run, and
 * what it threw is not shown (it may carry an address or a path).
 */
final class SelfTest
{
    /** @var list<class-string<Check>> In the order they are shown. */
    public const CHECKS = [
        DatabaseCheck::class,
        MigrationsCheck::class,
        WorkerCheck::class,
        SchedulerCheck::class,
        ReverbCheck::class,
        StorageCheck::class,
        AppKeyCheck::class,
        StoredSecretsCheck::class,
        PersonalDataCheck::class,
        RelyingPartyCheck::class,
        ProxyCheck::class,
        HttpsCheck::class,
        HstsCheck::class,
        TimeboxCheck::class,
    ];

    /** The checks a container of each process role stands or falls with (`tesserarr:health --role=`). */
    public const ROLE_CHECKS = [
        'web' => ['database', 'migrations', 'storage', 'app_key'],
        'worker' => ['database', 'worker'],
        'scheduler' => ['database', 'scheduler'],
        'reverb' => ['reverb'],
    ];

    public function __construct(private readonly Container $app) {}

    /**
     * @param  list<string>|null  $only  ids of the checks to run; null runs all
     */
    public function run(?array $only = null): SelfTestReport
    {
        $results = [];
        foreach (self::CHECKS as $class) {
            /** @var Check $check */
            $check = $this->app->make($class);
            if ($only !== null && ! in_array($check->id(), $only, true)) {
                continue;
            }
            try {
                $results[] = $check->run();
            } catch (Throwable) {
                $results[] = CheckResult::fail($check->id(), 'error');
            }
        }

        return new SelfTestReport($results);
    }
}
