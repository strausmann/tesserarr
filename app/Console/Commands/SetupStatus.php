<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Console\Commands\Concerns\FindsAccounts;
use App\Setup\SetupChecklist;
use App\Setup\SetupProgress;
use App\Setup\StepState;
use App\Setup\StepStatus;
use Illuminate\Console\Command;

/**
 * What the first run still lacks, as the setup wizard shows it (task 22a):
 * one line per step with its state, and "3 of 7". Reads the real state and
 * changes nothing; exit 0 whatever the state (it reports, it does not check),
 * 1 for an account that does not exist.
 *
 * Without `--user` the second factor is judged over every operator (done when
 * each has one); with `--user=<name>` for that account alone, which is what the
 * wizard shows that person. `--json` prints one object for scripts.
 */
final class SetupStatus extends Command
{
    use FindsAccounts;

    protected $signature = 'tesserarr:setup:status
        {--user= : judge the second factor of this account, by username}
        {--json : print the result as JSON}';

    protected $description = 'Show what the first run still lacks: each step with its state, and the progress';

    public function handle(SetupChecklist $checklist): int
    {
        $actor = Actor::console();
        if (is_string($this->option('user'))) {
            $user = $this->findAccount($this->option('user'));
            if ($user === null) {
                return self::FAILURE;
            }
            $actor = Actor::user($user);
        }

        $statuses = $checklist->forActor($actor);
        $progress = SetupProgress::of($statuses);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'steps' => array_map(fn (StepStatus $s) => $s->toArray(), $statuses),
                'progress' => $progress->toArray(),
                'complete' => $progress->complete,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        foreach ($statuses as $status) {
            $this->line(sprintf(
                '%-14s %-15s %s',
                $status->step->value,
                str_replace('_', ' ', $status->state->value),
                $status->state === StepState::NotApplicable ? '' : ($status->required ? 'required' : 'optional'),
            ));
        }
        $this->newLine();
        $next = $progress->next;
        $this->line(sprintf('%d of %d steps handled. %s', $progress->done, $progress->total, $progress->complete ? 'Every required step is done.' : 'Next: '.($next === null ? 'none' : $next->value).'.'));

        return self::SUCCESS;
    }
}
