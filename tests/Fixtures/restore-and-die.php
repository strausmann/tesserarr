<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Runs tesserarr:restore in a process of its own and kills that process with
// SIGKILL at the step named by the first argument (RestoreCommandTest): no
// catch, no finally, no rollback by the application.
//
// Arguments: step, database, backup directory, backup name.

use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

[, $step, $database, $directory, $backup] = $argv;

$application = require __DIR__.'/../../bootstrap/app.php';
$kernel = $application->make(Kernel::class);
$kernel->bootstrap();

function dieAt(string $step, string $now): void
{
    if ($step === $now) {
        posix_kill(posix_getpid(), SIGKILL);
    }
}

config(['tesserarr.backup.dir' => $directory]);
$application->bind(DatabaseSwap::class, fn () => new class(['database' => $database] + config('database.connections.pgsql'), $step) extends DatabaseSwap
{
    public function __construct(array $connection, private readonly string $step)
    {
        parent::__construct($connection);
    }

    public function create(string $name): void
    {
        parent::create($name);
        dieAt($this->step, 'create');
    }

    public function close(): void
    {
        parent::close();
        dieAt($this->step, 'close');
    }

    public function swap(string $replacement, string $kept): void
    {
        parent::swap($replacement, $kept);
        dieAt($this->step, 'swapped');
    }

    protected function rename(string $from, string $to): void
    {
        parent::rename($from, $to);
        dieAt($this->step, 'rename');
    }
});
$application->instance(DatabaseRestorer::class, new class($step) implements DatabaseRestorer
{
    public function __construct(private readonly string $step) {}

    public function verify(string $path): void {}

    public function restore(string $path, string $database): void
    {
        dieAt($this->step, 'load');
    }
});

exit($kernel->call('tesserarr:restore', ['file' => $backup]));
