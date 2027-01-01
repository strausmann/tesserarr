<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use Closure;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Lets only a part of the PHP threads wait for sign-in providers (ADR-0048). A request to a provider that does not
 * answer holds its thread until the time limit; without an end to their number, a few sign-in starts hold every
 * thread and nothing else is answered, the health check included.
 *
 * A request takes one place of its provider and one of all providers, held in the cache that all processes share.
 * A place frees itself when its holder died. With none free it waits shortly, as long as one of the holders is still
 * young: a provider that answers gives a place back in that time, one whose places are all held for longer does not,
 * and waiting for it would only hold another thread.
 */
final class ProviderSlots
{
    /** How long a request waits for a place at most. */
    public const WAIT_SECONDS = 3.0;

    /** A holder this old is not about to answer. A healthy provider answers within a second. */
    public const PATIENCE_SECONDS = 1.5;

    /** A place whose holder died is free again after this; longer than the time limit of one request. */
    private const HOLD_SECONDS = 30;

    private readonly int $total;

    private readonly int $perProvider;

    public function __construct(
        ?int $total = null,
        ?int $perProvider = null,
        private readonly float $wait = self::WAIT_SECONDS,
        private readonly float $patience = self::PATIENCE_SECONDS,
        private readonly int $hold = self::HOLD_SECONDS,
    ) {
        $this->total = $total ?? self::totalFor(self::cores());
        // One provider gets three quarters of them at most, rounded down, and at least one: from two places on the
        // others keep at least one.
        $this->perProvider = $perProvider ?? max(1, intdiv($this->total * 3, 4));
    }

    /**
     * FrankenPHP starts two threads per core, so this is half of them, and three of the four of a two-core host.
     */
    public static function totalFor(int $cores): int
    {
        return $cores < 2 ? 1 : max(3, $cores);
    }

    /**
     * @template T
     *
     * @param  string  $provider  what tells one provider from another: its host and port
     * @param  Closure(): T  $request
     * @return T
     *
     * @throws ProviderBusy when no place came free
     */
    public function run(string $provider, Closure $request): mixed
    {
        // Never inside a transaction: the rows it holds would wait for the provider, and with the cache in the
        // database the place would stay uncommitted, so that others wait for it instead of taking a free one.
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException('A sign-in provider is asked before a transaction, never inside one.');
        }
        $places = $this->take('sign-in-provider:'.hash('sha256', $provider));
        $taken = microtime(true);

        try {
            return $request();
        } finally {
            // A request that outlived its places leaves them alone: they may be another's by now. Nothing limits the
            // name resolution before a request. The cache counts in whole seconds, hence the one to spare.
            if (microtime(true) - $taken < $this->hold - 1) {
                foreach ($places as $place) {
                    Cache::forget($place);
                }
            }
        }
    }

    /**
     * @return array{string, string} the place of the provider and the one of all providers
     *
     * @throws ProviderBusy
     */
    private function take(string $provider): array
    {
        $until = microtime(true) + $this->wait;

        do {
            $own = $this->free($provider, $this->perProvider);
            $full = [$provider, $this->perProvider];
            if ($own !== null) {
                $shared = $this->free('sign-in-provider:all', $this->total);
                if ($shared !== null) {
                    return [$own, $shared];
                }
                Cache::forget($own);
                $full = ['sign-in-provider:all', $this->total];
            }
            if ($this->stalled(...$full)) {
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $until);

        throw new ProviderBusy;
    }

    /** Takes a free one of $count places and notes since when, or null. */
    private function free(string $name, int $count): ?string
    {
        for ($i = 0; $i < $count; $i++) {
            if (Cache::add("{$name}:{$i}", microtime(true), $this->hold)) {
                return "{$name}:{$i}";
            }
        }

        return null;
    }

    private function stalled(string $name, int $count): bool
    {
        for ($i = 0; $i < $count; $i++) {
            $since = Cache::get("{$name}:{$i}");
            if (! is_numeric($since) || microtime(true) - (float) $since < $this->patience) {
                return false;
            }
        }

        return true;
    }

    /**
     * The cores the web server counts for its threads: its CPU set, and its CPU quota if that is less. FrankenPHP 1.14
     * takes the quota from go.uber.org/automaxprocs 1.6, which rounds it down and does not go below one.
     *
     * @param  string  $status  where the kernel names the CPUs of this process
     * @param  string  $cgroup  where the limits of this container are (version 2, else version 1)
     */
    public static function cores(string $status = '/proc/self/status', string $cgroup = '/sys/fs/cgroup'): int
    {
        $cores = 0;
        if (preg_match('/^Cpus_allowed_list:\s*([\d,-]+)/m', (string) @file_get_contents($status), $found) === 1) {
            foreach (explode(',', $found[1]) as $range) {
                $ends = explode('-', $range);
                $cores += (int) ($ends[1] ?? $ends[0]) - (int) $ends[0] + 1;
            }
        }
        $cores = $cores > 0 ? $cores : 2;
        // Version 2 has one file, "quota period", with "max" for none; version 1 has two, with -1 for none.
        $limit = (string) @file_get_contents("{$cgroup}/cpu.max")
            ?: trim((string) @file_get_contents("{$cgroup}/cpu/cpu.cfs_quota_us")).' '.trim((string) @file_get_contents("{$cgroup}/cpu/cpu.cfs_period_us"));
        if (preg_match('/^(\d+) (\d+)/', $limit, $quota) === 1 && (int) $quota[2] > 0) {
            $cores = min($cores, max(1, intdiv((int) $quota[1], (int) $quota[2])));
        }

        return $cores;
    }
}
