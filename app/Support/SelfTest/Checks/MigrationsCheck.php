<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Database\Migrations\Migrator;
use Throwable;

/** Every migration of this release has run (`tesserarr:migrate` does it before the web process starts). */
final class MigrationsCheck implements Check
{
    public function __construct(private readonly Migrator $migrator) {}

    public function id(): string
    {
        return 'migrations';
    }

    public function run(): CheckResult
    {
        try {
            if (! $this->migrator->repositoryExists()) {
                return CheckResult::fail($this->id(), 'not_installed');
            }
            $files = $this->migrator->getMigrationFiles(array_values(array_unique([...$this->migrator->paths(), database_path('migrations')])));
            $pending = count(array_diff(array_keys($files), $this->migrator->getRepository()->getRan()));
        } catch (Throwable) {
            return CheckResult::fail($this->id(), 'unreadable');
        }

        return $pending === 0
            ? CheckResult::ok($this->id())
            : CheckResult::fail($this->id(), 'pending', ['count' => $pending]);
    }
}
