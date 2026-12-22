<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

use Illuminate\Support\Str;

/**
 * The record of one sweep run: which texts were made up for which flow, and
 * where any of them turned up at each checkpoint.
 *
 * A checkpoint after every step matters because a queued job lives in `jobs`
 * only until the worker has taken it: a search at the end would never see the
 * payload of a mail that was delivered meanwhile.
 *
 * Two kinds of text are searched:
 *  - an address (sweep-<random>@example.invalid): nowhere in plain text, not
 *    in a table, not in a log, not in a session, and not in a session once
 *    decoded;
 *  - a display name: free text the application keeps in plain text in the
 *    `users` table on purpose and may show again after a failed form (so it
 *    is in a decoded session), but a stored session, a queue job or a cache
 *    entry must not hold it in plain text. Only those tables and the
 *    Base64 forms of their payload are searched for it.
 */
final class Ledger
{
    /** Tables that hold transient copies of what a request or a job carried. */
    public const TRANSIENT_TABLES = ['sessions', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'job_batches'];

    /** @var array<string, string> address => flow */
    private array $addresses = [];

    /** @var array<string, string> display name => flow */
    private array $names = [];

    /** @var array<string, string> what was found => the step it was first found at */
    private array $found = [];

    private int $checkpoints = 0;

    public function address(string $flow): string
    {
        $address = 'sweep-'.Str::lower(Str::random(10)).'@example.invalid';
        $this->addresses[$address] = $flow;

        return $address;
    }

    public function displayName(string $flow): string
    {
        $name = 'Sweep Person '.Str::random(10);
        $this->names[$name] = $flow;

        return $name;
    }

    /** @return array<string, string> address => flow */
    public function addresses(): array
    {
        return $this->addresses;
    }

    /** @return array<string, string> display name => flow */
    public function names(): array
    {
        return $this->names;
    }

    public function checkpoints(): int
    {
        return $this->checkpoints;
    }

    /**
     * Searches everything for everything made up so far and records what was
     * found, each with the step it was found at.
     */
    public function check(string $step): void
    {
        $this->checkpoints++;

        $found = TableSweeper::scan(array_keys($this->addresses));
        foreach ($this->addresses as $address => $flow) {
            foreach ($found[$address] ?? [] as $where) {
                $this->record($step, "address of \"{$flow}\" in table {$where}");
            }
            foreach (SessionDecoder::find($address) as $where) {
                $this->record($step, "address of \"{$flow}\" in decoded {$where}");
            }
            foreach (LogSweeper::find($address) as $where) {
                $this->record($step, "address of \"{$flow}\" in log {$where}");
            }
        }

        $foundNames = $this->names === [] ? [] : TableSweeper::scan(array_keys($this->names), self::TRANSIENT_TABLES);
        foreach ($this->names as $name => $flow) {
            foreach ($foundNames[$name] ?? [] as $where) {
                $this->record($step, "display name of \"{$flow}\" in table {$where}");
            }
        }
    }

    /**
     * What was found, each once, with the step it first showed up at.
     *
     * @return list<string>
     */
    public function hits(): array
    {
        $hits = [];
        foreach ($this->found as $what => $step) {
            $hits[] = "[{$step}] {$what}";
        }

        return $hits;
    }

    private function record(string $step, string $what): void
    {
        $this->found[$what] ??= $step;
    }
}
