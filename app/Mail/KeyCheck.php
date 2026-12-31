<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Mfa\LiveSession;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LogicException;
use SensitiveParameter;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lets the library work on a key (KeyWork) in a process of its own, with an end in time and
 * memory. A key can name parameters and signatures that take the library
 * arbitrarily long or all the memory there is; inside a request that cannot be
 * stopped. A process of its own, not a fork: the web server runs PHP in
 * threads. A check that does not end properly is KeyCheckFailed.
 *
 * The process gets an empty environment but for KEPT: it reads input from
 * outside and needs none of the secrets of this one. No more than SLOTS run at
 * once for the web requests, and as many for the console and the queue, so
 * that requests cannot take the worker's turn, and one key check of theirs per signed-in account.
 * It refuses to run inside a database transaction.
 */
final class KeyCheck
{
    /**
     * Judging and encrypting take a few tenths of a second for the common keys and about 2 s for brainpool 512, which
     * PHP computes itself; the rest is room for a busy host. Well inside the time a mail job has beside its sending.
     */
    public const SECONDS = 8.0;

    public const MEMORY = '128M';

    public const SLOTS = 3;

    /** How long a check waits for one of the slots. */
    public const WAIT_SECONDS = 2.0;

    /** What the process inherits: how to find PHP and its settings, and the locale. */
    private const KEPT = ['PATH', 'LANG', 'LC_ALL', 'LC_CTYPE', 'PHPRC', 'PHP_INI_SCAN_DIR'];

    public function __construct(
        private readonly float $seconds = self::SECONDS,
        private readonly ?string $script = null,
        private readonly float $wait = self::WAIT_SECONDS,
    ) {}

    /**
     * What the key says of itself, after a probe was encrypted to it.
     *
     * @throws KeyCheckFailed
     */
    public function facts(#[SensitiveParameter] string $armored): KeyFacts
    {
        $turn = $this->turn();

        try {
            return $this->work($armored, 'probe')[0];
        } finally {
            $turn?->release();
        }
    }

    /**
     * $message encrypted to the key, as an armored OpenPGP message. Judging and encrypting run in the one process.
     *
     * @throws InvalidRecipientKey
     * @throws KeyCheckFailed
     */
    public function seal(#[SensitiveParameter] string $armored, #[SensitiveParameter] string $message): string
    {
        [$facts, $sealed] = $this->work($armored, $message);
        if ($sealed === null) {
            throw new InvalidRecipientKey($facts->reason ?? 'unreadable');
        }

        return $sealed;
    }

    /**
     * @return array{KeyFacts, ?string}
     *
     * @throws KeyCheckFailed
     */
    private function work(#[SensitiveParameter] string $armored, #[SensitiveParameter] string $message): array
    {
        // Never inside a transaction: the check takes seconds, the rows it holds would wait for it, and with the cache
        // in the database the slot it takes would stay uncommitted, so that others wait for it instead of taking a free one.
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException('A public key is checked before a transaction, never inside one.');
        }
        $slot = $this->slot();

        try {
            $php = (new PhpExecutableFinder)->find(false);
            $process = new Process(
                [$php === false ? 'php' : $php, '-d', 'memory_limit='.self::MEMORY, '-d', 'display_errors=0', '-d', 'log_errors=0', $this->script ?? base_path('scripts/judge-pgp-key.php')],
                env: self::environment(),
                input: json_encode(['key' => $armored, 'message' => base64_encode($message)], JSON_THROW_ON_ERROR),
                timeout: $this->seconds,
            );
            $process->run();
        } catch (ProcessException) {
            // It ran too long, a signal ended it (a segfault for one), or it did not start.
            throw new KeyCheckFailed;
        } finally {
            $slot->release();
        }

        $answer = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;
        $facts = is_array($answer) ? KeyFacts::fromArray($answer['facts'] ?? null) : null;
        if ($facts === null) {
            Log::warning('A public key check ended without an answer.', ['exit' => $process->getExitCode()]);

            throw new KeyCheckFailed;
        }
        $sealed = $answer['sealed'] ?? null;

        return [$facts, is_string($sealed) ? $sealed : null];
    }

    /**
     * Runs $work while holding the one place of the signed-in account: for a mail that a person seals inside their
     * request (the test mail), so that parallel requests of one account cannot take every slot that way.
     *
     * @param  callable(): mixed  $work  must not call facts(), which takes the same place
     *
     * @throws KeyCheckFailed while a check of this account runs
     */
    public function inTurn(callable $work): void
    {
        $turn = $this->turn();

        try {
            $work();
        } finally {
            $turn?->release();
        }
    }

    /**
     * A signed-in account has one check of a key at a time (facts(), inTurn()): however many requests it sends at
     * once, the other slots stay free for others. Refused at once, without waiting. Sealing a mail takes a slot
     * only, never this place: no mail is lost because its recipient, or whoever acts for them, is busy. Nobody is
     * signed in on the console and in the queue.
     *
     * @throws KeyCheckFailed when a check of this account runs already
     */
    private function turn(): ?Lock
    {
        $account = LiveSession::signedInAccount();
        if ($account === null) {
            return null;
        }
        $lock = Cache::lock("pgp-key-check:account:{$account->id}", (int) ceil($this->seconds + $this->wait) + 5);
        if (! $lock->get()) {
            throw new KeyCheckFailed(busy: true, running: true);
        }

        return $lock;
    }

    /**
     * One of the SLOTS of this side, held in the cache that all processes share. It frees itself when its holder died.
     *
     * @throws KeyCheckFailed when none came free in time
     */
    private function slot(): Lock
    {
        $side = app()->runningInConsole() ? 'console' : 'web';
        $until = microtime(true) + $this->wait;

        do {
            for ($slot = 0; $slot < self::SLOTS; $slot++) {
                $lock = Cache::lock("pgp-key-check:{$side}:{$slot}", (int) ceil($this->seconds) + 5);
                if ($lock->get()) {
                    return $lock;
                }
            }
            usleep(100_000);
        } while (microtime(true) < $until);

        throw new KeyCheckFailed(busy: true);
    }

    /**
     * Symfony passes on what getenv() and $_ENV hold; every name of those, and of $_SERVER, is switched off unless it
     * is one of KEPT.
     *
     * @return array<string, false>
     */
    private static function environment(): array
    {
        // Names only, to switch them off: Symfony passes $_ENV on, so it has to be looked at here.
        $names = array_map(strval(...), array_keys(getenv() + $_ENV + $_SERVER)); // @phpstan-ignore disallowed.variable (only the names, so that nothing of it is inherited)

        return array_fill_keys(array_diff($names, self::KEPT), false);
    }
}
